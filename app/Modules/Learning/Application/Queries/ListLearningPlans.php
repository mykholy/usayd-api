<?php

declare(strict_types=1);

namespace App\Modules\Learning\Application\Queries;

use App\Modules\Learning\Application\Ports\LearningPlanStore;
use DomainException;

final readonly class ListLearningPlans
{
    public function __construct(private LearningPlanStore $store) {}

    /**
     * @return array{items: list<mixed>, total: int}
     */
    public function execute(
        int $actorId,
        string $actorRole,
        ?string $status,
        ?int $userId,
        ?int $teacherId,
        int $page,
        int $perPage,
    ): array {
        if ($actorId < 1 || ! in_array($actorRole, ['learner', 'teacher', 'academic', 'admin'], true)) {
            throw new DomainException('learning_plan_scope_denied');
        }

        return $this->store->paginateForActor($actorId, $actorRole, $status, $userId, $teacherId, $page, $perPage);
    }
}
