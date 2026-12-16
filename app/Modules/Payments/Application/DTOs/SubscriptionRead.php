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
        if (trim($id) === '' || $learnerAccountId < 1 || trim($packageId) === '' || trim($status) === '' || $creditsRemaining < 0) {
            throw new InvalidArgumentException('invalid_subscription_projection');
        }
    }
}
