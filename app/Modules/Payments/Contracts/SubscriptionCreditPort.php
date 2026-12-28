<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

interface SubscriptionCreditPort
{
    /**
     * Lock the learner's subscription row and reserve one credit atomically inside the active DB transaction.
     */
    public function lockAndReserveOneCredit(int $subscriptionId, int $learnerId, ?int $programId): bool;

    /**
     * Lock the learner's subscription row and restore one credit atomically inside the active DB transaction.
     */
    public function lockAndRestoreOneCredit(int $subscriptionId, int $learnerId): bool;
}
