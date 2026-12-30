<?php

namespace App\Services\Payment;

use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Support\BusinessTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only place that moves a payment, its invoice and the ledger together.
 *
 * Lock order: invoice, then payment. Every method takes them in that order,
 * and takes the invoice before writing any payment row. Inserting a payment
 * makes PostgreSQL take a shared lock on its invoice (the foreign key check);
 * asking for the exclusive lock only afterwards means two payments each hold
 * the shared lock while waiting for the other to let go, which is a deadlock.
 */
class PaymentReconciler
{
    /**
     * Generate an unguessable transaction reference.
     *
     * "TRX-" plus a ULID is exactly 30 characters, SSLCommerz's documented
     * limit for `tran_id`. Do not lengthen it: the gateway would refuse the
     * checkout, or return an id that no longer matches our row.
     */
    public static function newTransactionId(): string
    {
        return 'TRX-'.Str::ulid();
    }

    /**
     * Record money already received (cash, cheque, bank or MFS transfer).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): Payment
    {
        return DB::transaction(function () use ($attributes) {
            $invoice = $this->lockInvoice($attributes['invoice_id'] ?? null);

            $payment = Payment::create(array_merge($attributes, ['status' => 'completed']));

            $this->rebalance($invoice);

            $this->writeLedger(
                $payment,
                type: 'income',
                category: 'rent',
                date: $payment->payment_date,
                description: "Manual payment ({$payment->payment_method}) — Tran #: {$payment->transaction_number}",
            );

            return $payment;
        });
    }

    /**
     * Mark a gateway payment captured and apply it to its invoice.
     *
     * Idempotent: a payment that is already completed is returned untouched.
     *
     * @param  array<string, mixed>  $gatewayFields
     */
    public function capture(Payment $payment, array $gatewayFields, string $description): Payment
    {
        return DB::transaction(function () use ($payment, $gatewayFields, $description) {
            [$invoice, $locked] = $this->lock($payment);

            if ($locked->status === 'completed') {
                return $locked;
            }

            $locked->update(array_merge($gatewayFields, ['status' => 'completed']));

            $this->rebalance($invoice);

            $this->writeLedger(
                $locked,
                type: 'income',
                category: 'rent',
                date: $locked->payment_date ?? BusinessTime::todayString(),
                description: $description,
            );

            return $locked;
        });
    }

    /**
     * Refund a payment and put its amount back on the invoice.
     *
     * Idempotent: a payment that is already refunded is returned untouched.
     */
    public function refund(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {
            [$invoice, $locked] = $this->lock($payment);

            if ($locked->status === 'refunded') {
                return $locked;
            }

            $locked->update(['status' => 'refunded']);

            $this->rebalance($invoice);

            $this->writeLedger(
                $locked,
                type: 'refund',
                category: 'advance_rent',
                date: BusinessTime::todayString(),
                description: "BD-008 advance rent refund — Tran #: {$locked->transaction_number}",
            );

            return $locked;
        });
    }

    /**
     * Lock a payment and its invoice, in the class-wide order.
     *
     * `invoice_id` is read before anything is locked. That is safe because no
     * code moves a payment to a different invoice.
     *
     * @return array{?Invoice, Payment}
     */
    private function lock(Payment $payment): array
    {
        $invoice = $this->lockInvoice($payment->invoice_id);

        $locked = Payment::query()
            ->whereKey($payment->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        return [$invoice, $locked];
    }

    private function lockInvoice(?int $invoiceId): ?Invoice
    {
        if ($invoiceId === null) {
            return null;
        }

        return Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
    }

    /**
     * Recompute a locked invoice's paid/due/status from its completed payments.
     *
     * Derived rather than incremented, so a retried callback or a corrected
     * payment row cannot drift the balance.
     */
    private function rebalance(?Invoice $invoice): void
    {
        if (! $invoice) {
            return;
        }

        $paid = (int) Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'completed')
            ->sum('amount');

        $due = max(0, (int) $invoice->total_amount - $paid);

        $invoice->update([
            'paid_amount' => $paid,
            'due_amount' => $due,
            'status' => $this->deriveStatus($invoice->status, $paid, $due),
        ]);
    }

    private function writeLedger(
        Payment $payment,
        string $type,
        string $category,
        CarbonInterface|string $date,
        string $description,
    ): void {
        LedgerEntry::create([
            'organization_id' => $payment->organization_id,
            'payment_id' => $payment->id,
            'invoice_id' => $payment->invoice_id,
            'type' => $type,
            'category' => $category,
            'amount' => $payment->amount,
            'entry_date' => $date,
            'description' => $description,
        ]);
    }

    /**
     * Invoice status implied by the money on it.
     *
     * `draft`, `overdue` and `cancelled` are set by other parts of the system
     * and are preserved when nothing has been paid — otherwise refunding the
     * last payment on an overdue invoice would quietly mark it merely unpaid.
     */
    private function deriveStatus(string $current, int $paid, int $due): string
    {
        if ($due === 0 && $paid > 0) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partially_paid';
        }

        return in_array($current, ['draft', 'overdue', 'cancelled'], true)
            ? $current
            : 'unpaid';
    }
}
