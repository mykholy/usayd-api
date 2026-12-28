<?php

declare(strict_types=1);

namespace App\Modules\Booking\Domain;

/**
 * Canonical booking lifecycle state machine (booking != lesson).
 * Mapping to Lesson state machine: pending -> DRAFT, confirmed -> CONFIRMED, completed -> COMPLETED, cancelled -> CANCELLED.
 */
enum BookingStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return $this !== self::Cancelled;
    }

    public function canBeCancelled(): bool
    {
        return $this->allowsTransitionTo(self::Cancelled);
    }

    public function canBeRescheduled(): bool
    {
        return $this === self::Pending || $this === self::Confirmed;
    }

    public function allowsTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Pending => [self::Confirmed, self::Completed, self::Cancelled],
            self::Confirmed => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        }, true);
    }

    /** @return list<string> */
    public static function cancellableValues(): array
    {
        return [self::Pending->value, self::Confirmed->value];
    }

    /** @return list<string> */
    public static function completableValues(): array
    {
        return [self::Pending->value, self::Confirmed->value];
    }
}
