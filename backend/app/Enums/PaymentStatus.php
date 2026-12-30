<?php

namespace App\Enums;

/**
 * Payment lifecycle. Anything not listed in canBecome() is not allowed.
 *
 *     pending ──► completed ──► refunded
 *        └──────► failed
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';

    public function canBecome(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Completed, self::Failed], true),
            self::Completed => $next === self::Refunded,
            self::Failed, self::Refunded, self::Cancelled => false,
        };
    }
}
