<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Persistence;

use App\Modules\Payments\Application\DTOs\SubscriptionRead;
use App\Modules\Payments\Application\Ports\SubscriptionReader;
use App\Modules\Payments\Contracts\SubscriptionCreditPort;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;

final class EloquentSubscriptionReader implements SubscriptionCreditPort, SubscriptionReader
{
    public function forLearner(int $learnerAccountId, int $limit): array
    {
        return Subscription::query()
            ->where('learner_id', $learnerAccountId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Subscription $s): SubscriptionRead => new SubscriptionRead(
                id: (string) $s->id,
                learnerAccountId: (int) $s->learner_id,
                packageId: $s->plan_code,
                status: $s->status,
                creditsRemaining: (int) $s->credits_remaining,
            ))
            ->values()->all();
    }

    public function lockAndReserveOneCredit(int $subscriptionId, int $learnerId, ?int $programId): bool
    {
        $subscription = Subscription::query()
            ->whereKey($subscriptionId)
            ->where('learner_id', $learnerId)
            ->lockForUpdate()
            ->first();

        if ($subscription === null || $subscription->status !== SubscriptionState::Active->value || $subscription->credits_remaining < 1) {
            return false;
        }

        if ($subscription->program_id !== null && $programId !== null && (int) $subscription->program_id !== $programId) {
            return false;
        }

        $subscription->decrement('credits_remaining');

        return true;
    }

    public function lockAndRestoreOneCredit(int $subscriptionId, int $learnerId): bool
    {
        $subscription = Subscription::query()
            ->whereKey($subscriptionId)
            ->where('learner_id', $learnerId)
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            return false;
        }

        if (! in_array($subscription->status, [SubscriptionState::Active->value, SubscriptionState::RenewalDue->value], true)) {
            return false;
        }

        $subscription->increment('credits_remaining');

        return true;
    }
}
