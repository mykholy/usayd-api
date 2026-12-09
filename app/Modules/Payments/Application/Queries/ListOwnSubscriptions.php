<?php

declare(strict_types=1);

namespace App\Modules\Payments\Application\Queries;

use App\Modules\Payments\Application\DTOs\SubscriptionRead;
use App\Modules\Payments\Application\Ports\SubscriptionReader;
use DomainException;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class ListOwnSubscriptions
{
    public function __construct(private SubscriptionReader $reader) {}

    /** @return list<SubscriptionRead> */
    public function execute(int $accountId, string $role, int $limit): array
    {
        if ($accountId < 1 || $role !== 'learner') {
            throw new DomainException('subscription_scope_denied');
        }

        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('invalid_subscription_limit');
        }

        $rows = $this->reader->forLearner($accountId, $limit);

        if (count($rows) > $limit) {
            throw new UnexpectedValueException('subscription_reader_limit_violation');
        }

        foreach ($rows as $row) {
            if (! $row instanceof SubscriptionRead || $row->learnerAccountId !== $accountId) {
                throw new UnexpectedValueException('subscription_reader_scope_violation');
            }
        }

        return $rows;
    }
}
