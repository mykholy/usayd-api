<?php

declare(strict_types=1);

namespace App\Modules\Learning\Http\Controllers\V1;

use App\Models\LearningPlan;
use App\Modules\Learning\Application\Actions\OverrideLearningPlan;
use App\Modules\Learning\Application\Actions\UpdateLearningPlan;
use App\Modules\Learning\Application\Queries\ListLearningPlans;
use App\Modules\Learning\Application\Queries\ShowLearningPlan;
use App\Modules\Learning\Http\Requests\ListLearningPlansRequest;
use App\Modules\Learning\Http\Requests\UpdateLearningPlanRequest;
use App\Modules\Learning\Http\Resources\LearningPlanResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class LearningPlanController
{
    public function index(ListLearningPlansRequest $request, ListLearningPlans $query): JsonResponse
    {
        $v = $request->validated();
        $user = $request->user();
        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);

        $result = $query->execute(
            actorId: (int) $user->id,
            actorRole: (string) $user->role,
            status: isset($v['status']) ? (string) $v['status'] : null,
            userId: isset($v['user_id']) ? (int) $v['user_id'] : null,
            teacherId: isset($v['teacher_id']) ? (int) $v['teacher_id'] : null,
            page: $page,
            perPage: $perPage,
        );

        return response()->json([
            'data' => LearningPlanResource::collection(collect($result['items']))->resolve($request),
            'meta' => [
                'total' => $result['total'],
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($result['total'] / $perPage)),
            ],
        ]);
    }

    public function show(LearningPlan $learningPlan, ShowLearningPlan $query): LearningPlanResource
    {
        Gate::authorize('view', $learningPlan);

        return new LearningPlanResource($query->execute($learningPlan));
    }

    public function update(UpdateLearningPlanRequest $request, LearningPlan $learningPlan, UpdateLearningPlan $action): LearningPlanResource
    {
        return new LearningPlanResource($action->execute($learningPlan, $request->toDto()));
    }

    public function override(Request $request, LearningPlan $learningPlan, OverrideLearningPlan $action): JsonResponse
    {
        $result = $action->execute($learningPlan, (string) $request->attributes->get('audit_purpose'), (string) ($request->user()?->role));

        return response()->json([
            'data' => new LearningPlanResource($result->plan),
            'audit_event_id' => $result->auditEventId,
        ]);
    }
}
