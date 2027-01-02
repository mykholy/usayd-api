<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminOperationsController extends Controller
{
    public function users(Request $request): JsonResponse
    {
        $v = $request->validate([
            'role' => ['nullable', 'string', Rule::in(UserRole::values())],
            'status' => ['nullable', 'string', Rule::in(['active', 'suspended', 'pending'])],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = $this->searchTerm($v);
        $q = User::query()
            ->when(isset($v['role']), fn (Builder $b) => $b->where('role', $v['role']))
            ->when(isset($v['status']), fn (Builder $b) => $b->where('status', $v['status']))
            ->when($term !== null, fn (Builder $b) => $b->where(function (Builder $sub) use ($term): void {
                $sub->where('name', 'like', $term)->orWhere('email', 'like', $term);
            }))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (User $u): array => [
            'id' => (int) $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'locale' => $u->locale,
            'country' => $u->country,
            'timezone' => $u->timezone,
            'role' => $u->role,
            'status' => $u->status,
            'created_at' => $u->created_at?->toIso8601String(),
        ]);
    }

    public function programs(Request $request): JsonResponse
    {
        $v = $request->validate([
            'is_published' => ['nullable', 'boolean'],
            'level' => ['nullable', 'string', 'max:64'],
            'audience' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = $this->searchTerm($v);
        $q = Program::query()
            ->when(array_key_exists('is_published', $v) && $v['is_published'] !== null, fn (Builder $b) => $b->where('is_published', (bool) $v['is_published']))
            ->when(isset($v['level']), fn (Builder $b) => $b->where('level', $v['level']))
            ->when(isset($v['audience']), fn (Builder $b) => $b->where('audience', $v['audience']))
            ->when($term !== null, fn (Builder $b) => $b->where(function (Builder $sub) use ($term): void {
                $sub->where('slug', 'like', $term)->orWhere('title_ar', 'like', $term)->orWhere('title_en', 'like', $term);
            }))
            ->orderBy('sort_order')
            ->orderBy('id');

        return $this->paginate($q, $v, fn (Program $p): array => $p->only(['id', 'slug', 'title_ar', 'title_en', 'summary_ar', 'summary_en', 'level', 'audience', 'duration_minutes', 'is_published', 'sort_order']));
    }

    public function storeProgram(Request $request): JsonResponse
    {
        $v = $request->validate([
            'slug' => ['required', 'string', 'max:120', 'unique:programs,slug'], 'title_ar' => ['required', 'string', 'max:180'], 'title_en' => ['required', 'string', 'max:180'],
            'summary_ar' => ['required', 'string', 'max:500'], 'summary_en' => ['required', 'string', 'max:500'], 'description_ar' => ['required', 'string'], 'description_en' => ['required', 'string'],
            'level' => ['required', 'string', 'max:64'], 'audience' => ['required', 'string', 'max:64'], 'duration_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'is_published' => ['nullable', 'boolean'], 'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);
        $p = DB::transaction(function () use ($v, $request): Program {
            $row = Program::query()->create($v + ['is_published' => (bool) ($v['is_published'] ?? false), 'sort_order' => (int) ($v['sort_order'] ?? 0)]);
            $this->audit($request, 'program', (string) $row->id, 'admin.program.created');

            return $row;
        });

        return response()->json(['data' => $p->toArray()], 201);
    }

    public function updateProgram(Request $request, string $programId): JsonResponse
    {
        $p = Program::query()->find(ctype_digit($programId) ? (int) $programId : 0) ?? throw ApiException::notFound();
        $v = $request->validate([
            'title_ar' => ['sometimes', 'string', 'max:180'], 'title_en' => ['sometimes', 'string', 'max:180'], 'summary_ar' => ['sometimes', 'string', 'max:500'], 'summary_en' => ['sometimes', 'string', 'max:500'],
            'description_ar' => ['sometimes', 'string'], 'description_en' => ['sometimes', 'string'], 'level' => ['sometimes', 'string', 'max:64'], 'audience' => ['sometimes', 'string', 'max:64'],
            'duration_minutes' => ['sometimes', 'integer', 'min:15', 'max:240'], 'is_published' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        DB::transaction(function () use ($p, $v, $request): void {
            $p->update($v);
            $this->audit($request, 'program', (string) $p->id, 'admin.program.updated');
        });

        return response()->json(['data' => $p->fresh()->toArray()]);
    }

    public function pricingPlans(Request $request): JsonResponse
    {
        $v = $request->validate([
            'market_code' => ['nullable', 'string', 'size:2'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = $this->searchTerm($v);
        $q = PricingPlan::query()
            ->when(isset($v['market_code']), fn (Builder $b) => $b->where('market_code', strtoupper((string) $v['market_code'])))
            ->when(isset($v['program_id']), fn (Builder $b) => $b->where('program_id', (int) $v['program_id']))
            ->when(array_key_exists('is_active', $v) && $v['is_active'] !== null, fn (Builder $b) => $b->where('is_active', (bool) $v['is_active']))
            ->when($term !== null, fn (Builder $b) => $b->where(function (Builder $sub) use ($term): void {
                $sub->where('code', 'like', $term)->orWhere('name_ar', 'like', $term)->orWhere('name_en', 'like', $term);
            }))
            ->orderBy('id');

        return $this->paginate($q, $v, fn (PricingPlan $p): array => $p->toArray());
    }

    public function storePricingPlan(Request $request): JsonResponse
    {
        $v = $request->validate([
            'market_code' => ['required', 'string', 'size:2', 'exists:markets,code'], 'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'code' => ['required', 'string', 'max:64', 'unique:pricing_plans,code'], 'name_ar' => ['required', 'string', 'max:150'], 'name_en' => ['required', 'string', 'max:150'],
            'currency_code' => ['required', 'string', 'size:3'], 'unit_amount_minor' => ['required', 'integer', 'min:0'], 'fraction_digits' => ['required', 'integer', 'min:0', 'max:3'],
            'lessons_per_month' => ['required', 'integer', 'min:1', 'max:60'], 'billing_period' => ['nullable', 'string', 'max:32'], 'is_active' => ['nullable', 'boolean'],
        ]);
        $row = DB::transaction(function () use ($v, $request): PricingPlan {
            $created = PricingPlan::query()->create($v + ['billing_period' => $v['billing_period'] ?? 'monthly', 'is_active' => (bool) ($v['is_active'] ?? false)]);
            $this->audit($request, 'pricing_plan', (string) $created->id, 'admin.pricing_plan.created');

            return $created;
        });

        return response()->json(['data' => $row->toArray()], 201);
    }

    public function updatePricingPlan(Request $request, string $planId): JsonResponse
    {
        $p = PricingPlan::query()->find(ctype_digit($planId) ? (int) $planId : 0) ?? throw ApiException::notFound();
        $v = $request->validate([
            'name_ar' => ['sometimes', 'string', 'max:150'], 'name_en' => ['sometimes', 'string', 'max:150'], 'unit_amount_minor' => ['sometimes', 'integer', 'min:0'],
            'lessons_per_month' => ['sometimes', 'integer', 'min:1', 'max:60'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($p, $v, $request): void {
            $p->update($v);
            $this->audit($request, 'pricing_plan', (string) $p->id, 'admin.pricing_plan.updated');
        });

        return response()->json(['data' => $p->fresh()->toArray()]);
    }

    public function teachers(Request $request): JsonResponse
    {
        $v = $request->validate([
            'is_published' => ['nullable', 'boolean'],
            'verification_status' => ['nullable', 'string', 'in:verified,unverified'],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = $this->searchTerm($v);
        $q = TeacherProfile::query()
            ->when(array_key_exists('is_published', $v) && $v['is_published'] !== null, fn (Builder $b) => $b->where('is_published', (bool) $v['is_published']))
            ->when(($v['verification_status'] ?? null) === 'verified', fn (Builder $b) => $b->whereNotNull('verified_at'))
            ->when(($v['verification_status'] ?? null) === 'unverified', fn (Builder $b) => $b->whereNull('verified_at'))
            ->when($term !== null, fn (Builder $b) => $b->where(function (Builder $sub) use ($term): void {
                $sub->where('display_name_ar', 'like', $term)->orWhere('display_name_en', 'like', $term);
            }))
            ->orderBy('id');

        $page = max(1, (int) ($v['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($v['per_page'] ?? 20)));
        $total = (clone $q)->count();
        $items = $q->forPage($page, $perPage)->get();
        $userStatuses = User::query()
            ->whereIn('id', $items->pluck('user_id')->filter()->unique()->all())
            ->pluck('status', 'id');

        return response()->json([
            'data' => $items->map(fn (TeacherProfile $t): array => $t->toArray() + [
                'is_verified' => $t->verified_at !== null,
                'user_status' => $userStatuses[$t->user_id] ?? null,
            ])->values()->all(),
            'meta' => ['total' => $total, 'per_page' => $perPage, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    public function storeTeacher(Request $request): JsonResponse
    {
        $v = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id', 'unique:teacher_profiles,user_id'],
            'display_name_ar' => ['required', 'string', 'max:150'], 'display_name_en' => ['required', 'string', 'max:150'],
            'bio_ar' => ['nullable', 'string'], 'bio_en' => ['nullable', 'string'], 'languages' => ['required', 'array', 'min:1'], 'is_published' => ['nullable', 'boolean'],
        ]);
        $row = DB::transaction(function () use ($v, $request): TeacherProfile {
            $created = TeacherProfile::query()->create($v + ['is_published' => (bool) ($v['is_published'] ?? false)]);
            $this->audit($request, 'teacher_profile', (string) $created->id, 'admin.teacher.created');

            return $created;
        });
        $userStatus = User::query()->whereKey($row->user_id)->value('status');

        return response()->json(['data' => $row->toArray() + ['is_verified' => $row->verified_at !== null, 'user_status' => $userStatus]], 201);
    }

    public function updateTeacher(Request $request, string $teacherId): JsonResponse
    {
        $t = TeacherProfile::query()->find(ctype_digit($teacherId) ? (int) $teacherId : 0) ?? throw ApiException::notFound();
        $v = $request->validate([
            'display_name_ar' => ['sometimes', 'string', 'max:150'], 'display_name_en' => ['sometimes', 'string', 'max:150'],
            'bio_ar' => ['nullable', 'string'], 'bio_en' => ['nullable', 'string'], 'languages' => ['sometimes', 'array', 'min:1'], 'is_published' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($t, $v, $request): void {
            $t->update($v);
            $this->audit($request, 'teacher_profile', (string) $t->id, 'admin.teacher.updated');
        });
        $fresh = $t->fresh();
        $userStatus = User::query()->whereKey($fresh->user_id)->value('status');

        return response()->json(['data' => $fresh->toArray() + ['is_verified' => $fresh->verified_at !== null, 'user_status' => $userStatus]]);
    }

    public function bookings(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', 'string', 'max:24'],
            'learner_id' => ['nullable', 'integer', 'min:1'],
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $q = Booking::query()
            ->when(isset($v['status']), fn (Builder $b) => $b->where('status', $v['status']))
            ->when(isset($v['learner_id']), fn (Builder $b) => $b->where('learner_id', (int) $v['learner_id']))
            ->when(isset($v['teacher_id']), fn (Builder $b) => $b->where('teacher_id', (int) $v['teacher_id']))
            ->when(isset($v['from']), fn (Builder $b) => $b->where('starts_at', '>=', $v['from']))
            ->when(isset($v['to']), fn (Builder $b) => $b->where('starts_at', '<=', $v['to']))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (Booking $b): array => $b->toArray());
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'learner_id' => ['nullable', 'integer', 'min:1'],
            'plan_code' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $q = Subscription::query()
            ->when(isset($v['status']), fn (Builder $b) => $b->where('status', $v['status']))
            ->when(isset($v['learner_id']), fn (Builder $b) => $b->where('learner_id', (int) $v['learner_id']))
            ->when(isset($v['plan_code']), fn (Builder $b) => $b->where('plan_code', $v['plan_code']))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (Subscription $s): array => $s->toArray());
    }

    public function payments(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'refund_status' => ['nullable', 'string', 'max:32'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'provider' => ['nullable', 'string', 'max:64'],
            'market_code' => ['nullable', 'string', 'size:2'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $q = PaymentTransaction::query()
            ->when(isset($v['status']), fn (Builder $b) => $b->where('status', $v['status']))
            ->when(isset($v['refund_status']), fn (Builder $b) => $b->where('refund_status', $v['refund_status']))
            ->when(isset($v['user_id']), fn (Builder $b) => $b->where('user_id', (int) $v['user_id']))
            ->when(isset($v['provider']), fn (Builder $b) => $b->where('provider', $v['provider']))
            ->when(isset($v['market_code']), fn (Builder $b) => $b->where('market_code', strtoupper((string) $v['market_code'])))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (PaymentTransaction $t): array => [
            'id' => (int) $t->id,
            'user_id' => (int) $t->user_id,
            'subscription_id' => $t->subscription_id !== null ? (int) $t->subscription_id : null,
            'pricing_plan_id' => $t->pricing_plan_id !== null ? (int) $t->pricing_plan_id : null,
            'market_code' => $t->market_code,
            'provider' => $t->provider,
            'status' => $t->status,
            'amount_minor' => (int) $t->amount_minor,
            'currency_code' => $t->currency_code,
            'refund_status' => $t->refund_status,
            'metadata' => $t->metadata,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'learner_id' => ['nullable', 'integer', 'min:1'],
            'booking_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $q = LessonReport::query()
            ->when(isset($v['status']), fn (Builder $b) => $b->where('status', $v['status']))
            ->when(isset($v['teacher_id']), fn (Builder $b) => $b->where('teacher_id', (int) $v['teacher_id']))
            ->when(isset($v['learner_id']), fn (Builder $b) => $b->where('learner_id', (int) $v['learner_id']))
            ->when(isset($v['booking_id']), fn (Builder $b) => $b->where('booking_id', (int) $v['booking_id']))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (LessonReport $r): array => $r->toArray());
    }

    public function auditEvents(Request $request): JsonResponse
    {
        $v = $request->validate([
            'action' => ['nullable', 'string', 'max:120'],
            'subject_type' => ['nullable', 'string', 'max:120'],
            'subject_id' => ['nullable', 'string', 'max:120'],
            'actor_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = $this->searchTerm($v);

        $q = AuditEvent::query()
            ->when(isset($v['action']), fn (Builder $b) => $b->where('action', $v['action']))
            ->when(isset($v['subject_type']), fn (Builder $b) => $b->where('subject_type', $v['subject_type']))
            ->when(isset($v['subject_id']), fn (Builder $b) => $b->where('subject_id', $v['subject_id']))
            ->when(isset($v['actor_id']), fn (Builder $b) => $b->where('actor_id', (int) $v['actor_id']))
            ->when(isset($v['from']), fn (Builder $b) => $b->where('created_at', '>=', $v['from']))
            ->when(isset($v['to']), fn (Builder $b) => $b->where('created_at', '<=', $v['to']))
            ->when($term !== null, fn (Builder $b) => $b->where(function (Builder $sub) use ($term): void {
                $sub->where('action', 'like', $term)
                    ->orWhere('subject_type', 'like', $term)
                    ->orWhere('subject_id', 'like', $term)
                    ->orWhere('purpose', 'like', $term);
            }))
            ->orderByDesc('id');

        return $this->paginate($q, $v, fn (AuditEvent $e): array => [
            'id' => (int) $e->id,
            'actor_id' => $e->actor_id !== null ? (int) $e->actor_id : null,
            'subject_type' => $e->subject_type,
            'subject_id' => $e->subject_id,
            'action' => $e->action,
            'purpose' => $e->purpose,
            'metadata' => $e->metadata,
            'created_at' => $e->created_at?->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function searchTerm(array $input): ?string
    {
        $raw = trim((string) ($input['search'] ?? $input['q'] ?? ''));
        if ($raw === '') {
            return null;
        }

        return '%'.addcslashes($raw, '%_\\').'%';
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $input
     */
    private function paginate(Builder $query, array $input, callable $map): JsonResponse
    {
        $page = max(1, (int) ($input['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($input['per_page'] ?? 20)));
        $total = (clone $query)->count();
        $items = $query->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map($map)->values()->all(),
            'meta' => ['total' => $total, 'per_page' => $perPage, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    private function audit(Request $request, string $subjectType, string $subjectId, string $action): void
    {
        AuditEvent::query()->create([
            'actor_id' => $request->user()->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action' => $action,
            'purpose' => (string) $request->attributes->get('audit_purpose', 'Admin operation'),
        ]);
    }
}
