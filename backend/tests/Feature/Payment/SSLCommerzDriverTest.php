<?php

namespace Tests\Feature\Payment;

use App\Models\Invoice;
use App\Services\Payment\Drivers\SSLCommerzDriver;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Sleep;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The live driver, talking real HTTP to a stand-in gateway.
 *
 * Http::fake() would skip the HTTP client itself, which is what a Guzzle
 * upgrade changes. These check what actually goes over the wire.
 */
class SSLCommerzDriverTest extends TestCase
{
    private Process $server;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = tempnam(sys_get_temp_dir(), 'gateway');
        $address = '127.0.0.1:'.$this->freePort();

        $this->server = new Process(
            [PHP_BINARY, '-S', $address, __DIR__.'/fake-sslcommerz.php'],
            env: ['FAKE_GATEWAY_LOG' => $this->log],
        );
        $this->server->start();
        $this->waitForServer("http://{$address}/ready");

        config([
            'services.sslcommerz.base_url' => "http://{$address}/",
            'services.sslcommerz.store_id' => 'test-store',
            'services.sslcommerz.store_passwd' => 'p&ss=word',
        ]);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        unlink($this->log);

        parent::tearDown();
    }

    public function test_it_opens_a_session_with_a_form_post(): void
    {
        $session = (new SSLCommerzDriver)->initiatePayment($this->invoice(), 'TRX-1');

        $this->assertSame('https://pay.example/session', $session['gateway_url']);
        $this->assertSame('KEY-1', $session['session_key']);

        [$request] = $this->requests();
        $this->assertSame(['POST', '/gwprocess/v4/api.php'], [$request['method'], $request['path']]);
        $this->assertSame('application/x-www-form-urlencoded', $request['type']);
        $this->assertSame('10000.50', $request['form']['total_amount']);
        $this->assertSame('TRX-1', $request['form']['tran_id']);
        $this->assertSame('p&ss=word', $request['form']['store_passwd']);
    }

    public function test_it_reports_a_refused_session(): void
    {
        config(['services.sslcommerz.store_id' => 'wrong-store']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to open a payment session');

        (new SSLCommerzDriver)->initiatePayment($this->invoice(), 'TRX-1');
    }

    public function test_it_trusts_the_amount_the_gateway_reports(): void
    {
        $result = (new SSLCommerzDriver)->validateCallback([
            'tran_id' => 'TRX-1',
            'val_id' => 'good',
            'amount' => '1.00',
        ]);

        $this->assertTrue($result->valid);
        $this->assertSame(1000050, $result->amountPoisha);
        $this->assertSame('BKASH-BKASH', $result->cardType);

        [$request] = $this->requests();
        $this->assertSame('GET', $request['method']);
        $this->assertSame(
            ['val_id' => 'good', 'store_id' => 'test-store', 'store_passwd' => 'p&ss=word', 'format' => 'json'],
            $request['query'],
        );
    }

    public function test_it_rejects_what_the_gateway_does_not_confirm(): void
    {
        $driver = new SSLCommerzDriver;

        $this->assertFalse($driver->validateCallback(['tran_id' => 'TRX-1', 'val_id' => 'invalid'])->valid);
        $this->assertFalse($driver->validateCallback(['tran_id' => 'TRX-1', 'val_id' => 'other-transaction'])->valid);
    }

    public function test_an_outage_is_retried_and_never_counts_as_paid(): void
    {
        try {
            (new SSLCommerzDriver)->validateCallback(['tran_id' => 'TRX-1', 'val_id' => 'outage']);
            $this->fail('An outage must not produce a result.');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }

        $this->assertCount(2, $this->requests());
    }

    private function invoice(): Invoice
    {
        $invoice = new Invoice(['invoice_number' => 'INV-1', 'due_amount' => 1000050]);

        return $invoice->setRelation('tenant', null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requests(): array
    {
        return array_map(
            fn (string $line) => json_decode($line, true),
            file($this->log, FILE_IGNORE_NEW_LINES),
        );
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private function waitForServer(string $url): void
    {
        for ($i = 0; $i < 250; $i++) {
            if (@file_get_contents($url) === 'ok') {
                return;
            }

            Sleep::for(20)->milliseconds();
        }

        $this->fail('The stand-in gateway did not start: '.$this->server->getErrorOutput());
    }
}
