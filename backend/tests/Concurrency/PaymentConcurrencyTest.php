<?php

namespace Tests\Concurrency;

use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real processes racing on real row locks.
 *
 * RefreshDatabase wraps each test in one uncommitted transaction, which other
 * connections cannot see, so these tests commit their data and rebuild the
 * schema instead. SQLite has no row locks, so they need PostgreSQL. CI runs
 * with --fail-on-skipped, so they cannot be skipped there unnoticed.
 *
 * The cache driver is `array`, which is private to each process. The gateway's
 * Cache::lock therefore protects nothing here: only the database does.
 */
class PaymentConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private const GATE = 424242;

    private User $owner;

    private Organization $organization;

    private Tenant $tenant;

    private Invoice $invoice;

    protected function setUp(): void
    {
        // Checked before booting, so SQLite runs do not migrate for nothing.
        if (env('DB_CONNECTION') !== 'pgsql') {
            $this->markTestSkipped('Row locking needs PostgreSQL.');
        }

        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->owner = User::factory()->create();
        $this->organization = Organization::factory()->create();

        OrganizationMember::create([
            'user_id' => $this->owner->id,
            'organization_id' => $this->organization->id,
            'is_owner' => true,
            'status' => 'active',
        ]);

        $this->tenant = Tenant::factory()->create(['organization_id' => $this->organization->id]);

        $this->invoice = Invoice::create([
            'organization_id' => $this->organization->id,
            'tenant_id' => $this->tenant->id,
            'invoice_number' => 'INV-202608-RACE',
            'billing_period_month' => 8,
            'billing_period_year' => 2026,
            'issue_date' => '2026-08-01',
            'due_date' => '2026-08-05',
            'subtotal_amount' => 1000000,
            'total_amount' => 1000000,
            'paid_amount' => 0,
            'due_amount' => 1000000,
            'status' => 'unpaid',
        ]);
    }

    public function test_simultaneous_payments_on_one_invoice_are_all_recorded(): void
    {
        $responses = $this->race(array_fill(0, 10, $this->manualPayment(500)));

        $this->assertStatuses(array_fill(0, 10, 201), $responses);
        $this->assertInvoice(paid: 500000, due: 500000, status: 'partially_paid');
        $this->assertLedger(income: 10, refund: 0);
    }

    public function test_simultaneous_duplicate_callbacks_capture_once(): void
    {
        $payment = $this->payment('pending', 1000000);

        $responses = $this->race(array_fill(0, 8, $this->gatewayCallback($payment)));

        $this->assertStatuses(array_fill(0, 8, 200), $responses);
        $this->assertInvoice(paid: 1000000, due: 0, status: 'paid');
        $this->assertLedger(income: 1, refund: 0);
    }

    public function test_a_refund_racing_replayed_callbacks_stays_refunded(): void
    {
        $payment = $this->payment('completed', 1000000);
        $this->invoice->update(['paid_amount' => 1000000, 'due_amount' => 0, 'status' => 'paid']);

        $responses = $this->race([
            ...array_fill(0, 4, $this->refund($payment)),
            ...array_fill(0, 4, $this->gatewayCallback($payment)),
        ]);

        // One refund wins; the other three are told it already happened.
        $this->assertStatuses([200, 200, 200, 200, 200, 422, 422, 422], $responses);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertInvoice(paid: 0, due: 1000000, status: 'unpaid');
        $this->assertLedger(income: 0, refund: 1);
    }

    public function test_captures_refunds_and_manual_payments_can_share_an_invoice(): void
    {
        $refundable = $this->payment('completed', 100000);
        $pending = $this->payment('pending', 200000);

        $responses = $this->race([
            $this->refund($refundable),
            $this->gatewayCallback($pending),
            ...array_fill(0, 6, $this->manualPayment(500)),
        ]);

        $this->assertStatuses([200, 200, 201, 201, 201, 201, 201, 201], $responses);
        $this->assertInvoice(paid: 500000, due: 500000, status: 'partially_paid');
        $this->assertLedger(income: 7, refund: 1);
    }

    /**
     * Send every request from its own process at the same moment.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array{status: int, body: string}>
     */
    private function race(array $jobs): array
    {
        DB::selectOne('select pg_advisory_lock(?)', [self::GATE]);

        $processes = array_map(function (array $job) {
            $process = new Process(
                [PHP_BINARY, __DIR__.'/worker.php', json_encode($job + ['gate' => self::GATE])],
                timeout: 60,
            );
            $process->start();

            return $process;
        }, $jobs);

        try {
            $this->waitUntilQueued($processes);
        } finally {
            DB::selectOne('select pg_advisory_unlock(?)', [self::GATE]);
        }

        return array_map(function (Process $process) {
            $process->wait();

            return json_decode($process->getOutput(), true)
                ?? $this->fail('Worker crashed: '.$process->getOutput().$process->getErrorOutput());
        }, $processes);
    }

    /**
     * @param  list<Process>  $processes
     */
    private function waitUntilQueued(array $processes): void
    {
        $deadline = microtime(true) + 30;

        do {
            $waiting = DB::table('pg_locks')
                ->where('locktype', 'advisory')
                ->where('objid', self::GATE)
                ->where('granted', false)
                ->count();

            if ($waiting === count($processes)) {
                return;
            }

            Sleep::for(20)->milliseconds();
        } while (microtime(true) < $deadline);

        $this->fail("Only {$waiting} of ".count($processes).' workers reached the starting gate.');
    }

    private function payment(string $status, int $amount): Payment
    {
        return Payment::create([
            'organization_id' => $this->organization->id,
            'invoice_id' => $this->invoice->id,
            'tenant_id' => $this->tenant->id,
            'transaction_number' => 'TRX-RACE-'.$status,
            'payment_method' => 'sslcommerz',
            'amount' => $amount,
            'payment_date' => '2026-08-01',
            'status' => $status,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function manualPayment(int $amountBdt): array
    {
        return $this->asOwner('/api/v1/payments', [
            'invoice_id' => $this->invoice->id,
            'tenant_id' => $this->tenant->id,
            'amount_bdt' => $amountBdt,
            'payment_method' => 'cash',
            'payment_date' => '2026-08-01',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function refund(Payment $payment): array
    {
        return $this->asOwner("/api/v1/payments/{$payment->id}/refund", []);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function asOwner(string $uri, array $body): array
    {
        return [
            'uri' => $uri,
            'body' => $body,
            'user_id' => $this->owner->id,
            'organization_id' => $this->organization->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewayCallback(Payment $payment): array
    {
        return [
            'uri' => '/api/v1/gateway/sslcommerz/ipn',
            'body' => [
                'tran_id' => $payment->transaction_number,
                'amount' => number_format($payment->amount / 100, 2, '.', ''),
                'signature' => hash_hmac(
                    'sha256',
                    $payment->transaction_number.'|'.$payment->amount,
                    (string) config('services.sslcommerz.store_passwd'),
                ),
            ],
        ];
    }

    /**
     * @param  list<int>  $expected
     * @param  list<array{status: int, body: string}>  $responses
     */
    private function assertStatuses(array $expected, array $responses): void
    {
        $actual = array_column($responses, 'status');
        sort($actual);

        $this->assertSame($expected, $actual, json_encode($responses, JSON_PRETTY_PRINT));
    }

    private function assertInvoice(int $paid, int $due, string $status): void
    {
        $invoice = $this->invoice->fresh();

        $this->assertSame(
            [$paid, $due, $status],
            [$invoice->paid_amount, $invoice->due_amount, $invoice->status],
        );
    }

    private function assertLedger(int $income, int $refund): void
    {
        $this->assertSame($income, LedgerEntry::where('type', 'income')->count(), 'income entries');
        $this->assertSame($refund, LedgerEntry::where('type', 'refund')->count(), 'refund entries');
    }
}
