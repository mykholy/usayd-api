<?php

namespace Tests\Unit\Payments;

use App\Modules\Payments\Domain\SubscriptionState;
use PHPUnit\Framework\TestCase;

class SubscriptionStateTest extends TestCase
{
    public function test_only_canonical_edges_are_permitted(): void
    {
        $expected = [
            'PENDING_PAYMENT' => ['ACTIVE', 'EXPIRED'],
            'ACTIVE' => ['RENEWAL_DUE', 'REFUND_PENDING', 'CANCELLED'],
            'RENEWAL_DUE' => ['ACTIVE', 'SUSPENDED'],
            'REFUND_PENDING' => ['PARTIALLY_REFUNDED', 'REFUNDED'],
        ];

        foreach (SubscriptionState::cases() as $from) {
            foreach (SubscriptionState::cases() as $to) {
                $this->assertSame(
                    in_array($to->value, $expected[$from->value] ?? [], true),
                    $from->allowsTransitionTo($to),
                    $from->value.' -> '.$to->value
                );
            }
        }
    }

    public function test_refunded_and_expired_cannot_be_reactivated_by_replayed_event(): void
    {
        $this->assertFalse(SubscriptionState::Refunded->allowsTransitionTo(SubscriptionState::Active));
        $this->assertFalse(SubscriptionState::Expired->allowsTransitionTo(SubscriptionState::Active));
        $this->assertFalse(SubscriptionState::Active->allowsTransitionTo(SubscriptionState::Active));
    }
}
