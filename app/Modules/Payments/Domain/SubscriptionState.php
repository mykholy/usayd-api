<?php

namespace App\Modules\Payments\Domain;

/** Internal canonical lifecycle candidate; not an API enum or payment authorization. */
enum SubscriptionState: string
{
    case PendingPayment = 'PENDING_PAYMENT';
    case Active = 'ACTIVE';
    case RenewalDue = 'RENEWAL_DUE';
    case Suspended = 'SUSPENDED';
    case RefundPending = 'REFUND_PENDING';
    case PartiallyRefunded = 'PARTIALLY_REFUNDED';
    case Refunded = 'REFUNDED';
    case Expired = 'EXPIRED';
    case Cancelled = 'CANCELLED';

    /** Structural edges only. A caller must independently establish authority and evidence. */
    public function allowsTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::PendingPayment => [self::Active, self::Expired],
            self::Active => [self::RenewalDue, self::RefundPending, self::Cancelled],
            self::RenewalDue => [self::Active, self::Suspended],
            self::RefundPending => [self::PartiallyRefunded, self::Refunded],
            default => [],
        }, true);
    }
}
