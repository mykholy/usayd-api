<?php

declare(strict_types=1);

namespace App\Modules\Payments\Application\Ports;

use App\Modules\Payments\Application\DTOs\SubscriptionRead;

interface SubscriptionReader
{
    /** @return list<SubscriptionRead> */
    public function forLearner(int $learnerAccountId, int $limit): array;
}
