<?php

namespace App\Exceptions;

use App\Enums\PaymentStatus;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Thrown when a payment is asked to make a status change its lifecycle does
 * not allow, such as capturing a refunded payment.
 */
class InvalidPaymentTransitionException extends RuntimeException
{
    public function __construct(
        public readonly PaymentStatus $from,
        public readonly PaymentStatus $to,
    ) {
        parent::__construct($from === $to
            ? "Payment is already {$from->value}."
            : "A {$from->value} payment cannot become {$to->value}.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
