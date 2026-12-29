<?php

declare(strict_types=1);

namespace App\Modules\Learning\Application\Ports;

use App\Models\LearningPlan;
use App\Modules\Learning\Application\DTOs\LearningPlanData;
use App\Modules\Learning\Application\DTOs\OverrideResult;

interface LearningPlanStore
{
    /**
     * @return array{items: list<LearningPlan>, total: int}
     */
    public function paginateForActor(
        int $actorId,
        string $actorRole,
        ?string $status,
        ?int $userId,
        ?int $teacherId,
        int $page,
        int $perPage,
    ): array;

    public function update(LearningPlan $plan, LearningPlanData $data): LearningPlan;

    public function override(LearningPlan $plan, string $purpose, string $actorRole): OverrideResult;
}
