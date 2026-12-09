<?php

declare(strict_types=1);

namespace App\Modules\Payments\Application\DTOs;

use InvalidArgumentException;

final readonly class SubscriptionRead
{
    public function __construct(
        public string $id,
        public int $learnerAccountId,
        public string $packageId,
        public string $status,
        public int $creditsRemaining,
    ) {
        if ($id === '' || $learnerAccountId < 1 || $packageId === '' || $status === '' || $creditsRemaining < 0) {
            throw new InvalidArgumentException('invalid_subscription_projection');
        }
    }
}
