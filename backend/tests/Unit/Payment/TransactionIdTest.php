<?php

namespace Tests\Unit\Payment;

use App\Services\Payment\PaymentReconciler;
use PHPUnit\Framework\TestCase;

class TransactionIdTest extends TestCase
{
    /**
     * SSLCommerz documents tran_id as string(30). Our own column allows 50, so
     * the database would not catch an id that only the gateway refuses.
     */
    public function test_a_transaction_id_fits_the_gateway_limit(): void
    {
        $this->assertMatchesRegularExpression(
            '/^TRX-[0-9A-HJKMNP-TV-Z]{26}$/',
            PaymentReconciler::newTransactionId(),
        );
        $this->assertSame(30, strlen(PaymentReconciler::newTransactionId()));
    }

    public function test_transaction_ids_do_not_repeat(): void
    {
        $ids = array_map(fn () => PaymentReconciler::newTransactionId(), range(1, 1000));

        $this->assertCount(1000, array_unique($ids));
    }
}
