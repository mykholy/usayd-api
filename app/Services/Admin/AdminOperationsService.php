<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\FeatureFlag;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use App\Support\Database\ResilientTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AdminOperationsService
{
    /** @return array<string, mixed> */
    public function summary(): array
    {
        $now = now()->utc();
        $uRole = $this->countsBy(User::query(), 'role');
        $uStat = $this->countsBy(User::query(), 'status');
        $bStat = $this->countsBy(Booking::query(), 'status');
        $sStat = $this->countsBy(Subscription::query(), 'status');
        $pStat = $this->countsBy(PaymentTransaction::query(), 'status');
        $rStat = $this->countsBy(LessonReport::query(), 'status');

        return [
            'generated_at' => $now->toIso8601String(),
            'users' => [
                'total' => array_sum($uRole),
                'active' => $uStat['active'] ?? 0,
                'suspended' => $uStat['suspended'] ?? 0,
                'by_role' => [
                    'learner' => $uRole['learner'] ?? 0, 'teacher' => $uRole['teacher'] ?? 0,
                    'academic' => $uRole['academic'] ?? 0, 'support' => $uRole['support'] ?? 0,
                    'finance' => $uRole['finance'] ?? 0, 'admin' => $uRole['admin'] ?? 0,
                ],
            ],
            'teachers' => ['total' => TeacherProfile::query()->count(), 'published' => TeacherProfile::query()->where('is_published', true)->count()],
            'programs' => ['total' => Program::query()->count(), 'published' => Program::query()->where('is_published', true)->count()],
            'pricing_plans' => ['total' => PricingPlan::query()->count(), 'active' => PricingPlan::query()->where('is_active', true)->count()],
            'bookings' => [
                'total' => array_sum($bStat), 'confirmed' => $bStat['confirmed'] ?? 0,
                'cancelled' => $bStat['cancelled'] ?? 0, 'completed' => $bStat['completed'] ?? 0,
                'upcoming_7d' => Booking::query()->where('status', 'confirmed')->whereBetween('starts_at', [$now, $now->copy()->addDays(7)])->count(),
            ],
            'subscriptions' => [
                'total' => array_sum($sStat),
                'active' => $sStat[SubscriptionState::Active->value] ?? 0,
                'refund_pending' => $sStat[SubscriptionState::RefundPending->value] ?? 0,
                'suspended' => $sStat[SubscriptionState::Suspended->value] ?? 0,
                'cancelled' => $sStat[SubscriptionState::Cancelled->value] ?? 0,
                'refunded' => $sStat[SubscriptionState::Refunded->value] ?? 0,
                'expired' => $sStat[SubscriptionState::Expired->value] ?? 0,
            ],
            'payments' => [
                'total' => array_sum($pStat), 'succeeded' => $pStat['succeeded'] ?? 0,
                'pending' => $pStat['pending'] ?? 0, 'failed' => $pStat['failed'] ?? 0,
                'refund_requested' => PaymentTransaction::query()->where('refund_status', 'requested')->count(),
                'refunded' => PaymentTransaction::query()->where('refund_status', 'refunded')->count(),
            ],
            'reports' => ['total' => array_sum($rStat), 'draft' => $rStat['draft'] ?? 0, 'published' => $rStat['published'] ?? 0],
            'feature_flags' => ['total' => FeatureFlag::query()->count(), 'enabled' => FeatureFlag::query()->where('is_enabled', true)->count()],
            'audit_events' => ['total' => AuditEvent::query()->count(), 'last_24h' => AuditEvent::query()->where('created_at', '>=', $now->copy()->subDay())->count()],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function roles(): array
    {
        $totals = $this->countsBy(User::query(), 'role');
        $actives = $this->countsBy(User::query()->where('status', 'active'), 'role');
        $scopes = [
            UserRole::LEARNER->value => ['catalog.read', 'bookings.manage_own', 'classroom.join_own', 'subscriptions.manage_own', 'reports.read_own'],
            UserRole::TEACHER->value => ['availability.manage_own', 'bookings.read_assigned', 'classroom.conduct_assigned', 'attendance.record', 'reports.author'],
            UserRole::ACADEMIC->value => ['learning_plans.manage', 'reports.read_scoped', 'teachers.review_scoped'],
            UserRole::SUPPORT->value => ['bookings.assist_scoped', 'users.read_scoped'],
            UserRole::FINANCE->value => ['payments.read_scoped', 'subscriptions.read_scoped', 'refunds.audit_scoped'],
            UserRole::ADMIN->value => ['admin.console', 'users.manage', 'catalog.manage', 'feature_flags.manage', 'subscriptions.manage', 'refunds.decide', 'audit_events.read'],
        ];

        return array_map(fn (UserRole $r): array => [
            'role' => $r->value,
            'label' => __("admin.roles.{$r->value}.label"),
            'description' => __("admin.roles.{$r->value}.description"),
            'users_count' => $totals[$r->value] ?? 0,
            'active_users_count' => $actives[$r->value] ?? 0,
            'permissions' => $scopes[$r->value] ?? [],
        ], UserRole::cases());
    }

    /**
     * @param  array{status?: string, role?: string}  $validated
     * @return array<string, mixed>
     */
    public function updateUser(User $actor, string $userId, array $validated, string $purpose): array
    {
        if (! ctype_digit($userId)) {
            throw ApiException::notFound();
        }
        $targetId = (int) $userId;
        if ($targetId === (int) $actor->id && ((isset($validated['status']) && $validated['status'] !== 'active') || (isset($validated['role']) && $validated['role'] !== UserRole::ADMIN->value))) {
            AuditEvent::query()->create([
                'actor_id' => $actor->id, 'subject_type' => 'user', 'subject_id' => (string) $targetId,
                'action' => 'admin.user.self_modification_denied', 'purpose' => $purpose,
                'metadata' => ['requested_status' => $validated['status'] ?? null, 'requested_role' => $validated['role'] ?? null],
            ]);
            throw ApiException::forbidden(__('admin.self_modification_forbidden'));
        }

        return ResilientTransaction::run(function () use ($actor, $targetId, $validated, $purpose): array {
            $target = User::query()->whereKey($targetId)->lockForUpdate()->first() ?? throw ApiException::notFound();
            $oldStatus = (string) $target->status;
            $oldRole = (string) $target->role;
            $updates = array_intersect_key($validated, array_flip(['status', 'role']));
            $target->update($updates);
            $revoked = ($updates['status'] ?? null) === 'suspended' ? $target->tokens()->delete() : 0;

            AuditEvent::query()->create([
                'actor_id' => $actor->id, 'subject_type' => 'user', 'subject_id' => (string) $target->id,
                'action' => 'admin.user.updated', 'purpose' => $purpose,
                'metadata' => ['old_status' => $oldStatus, 'new_status' => (string) $target->status, 'old_role' => $oldRole, 'new_role' => (string) $target->role, 'tokens_revoked' => $revoked],
            ]);

            return self::serializeUser($target);
        });
    }

    /**
     * @param  array{status?: string, credits_delta?: int}  $validated
     * @return array<string, mixed>
     */
    public function updateSubscription(User $actor, string $subscriptionId, array $validated, string $purpose): array
    {
        if (! ctype_digit($subscriptionId)) {
            throw ApiException::notFound();
        }

        return ResilientTransaction::run(function () use ($actor, $subscriptionId, $validated, $purpose): array {
            $sub = Subscription::query()->whereKey((int) $subscriptionId)->lockForUpdate()->first() ?? throw ApiException::notFound();
            $oldStatus = (string) $sub->status;
            $oldCredits = (int) $sub->credits_remaining;
            $delta = isset($validated['credits_delta']) ? (int) $validated['credits_delta'] : 0;
            $newCredits = $oldCredits + $delta;
            if ($newCredits < 0) {
                throw ApiException::conflict(__('admin.subscription_negative_credits'));
            }
            $updates = ['credits_remaining' => $newCredits] + (isset($validated['status']) ? ['status' => $validated['status']] : []);
            $sub->update($updates);

            AuditEvent::query()->create([
                'actor_id' => $actor->id, 'subject_type' => 'subscription', 'subject_id' => (string) $sub->id,
                'action' => 'admin.subscription.updated', 'purpose' => $purpose,
                'metadata' => ['learner_id' => (int) $sub->learner_id, 'old_status' => $oldStatus, 'new_status' => (string) $sub->status, 'old_credits' => $oldCredits, 'new_credits' => $newCredits, 'credits_delta' => $delta],
            ]);

            return $sub->fresh()->toArray();
        });
    }

    /**
     * @param  array{decision: string, note?: string|null}  $validated
     * @return array{payment: array<string, mixed>, message: string}
     */
    public function decideRefund(User $actor, string $paymentId, array $validated, string $purpose): array
    {
        if (! ctype_digit($paymentId)) {
            throw ApiException::notFound();
        }

        return ResilientTransaction::run(function () use ($actor, $paymentId, $validated, $purpose): array {
            $lookup = PaymentTransaction::query()->find((int) $paymentId) ?? throw ApiException::notFound();
            // Lock order: Subscription -> PaymentTransaction (matches SubscriptionLifecycleService).
            $sub = $lookup->subscription_id !== null ? Subscription::query()->whereKey((int) $lookup->subscription_id)->lockForUpdate()->first() : null;
            $tx = PaymentTransaction::query()->whereKey((int) $paymentId)->lockForUpdate()->first() ?? throw ApiException::notFound();

            if ($tx->status !== 'succeeded' || $tx->refund_status !== 'requested') {
                throw ApiException::conflict(__('admin.refund_not_pending'));
            }
            $approved = $validated['decision'] === 'approve';
            $nextRefund = $approved ? 'refunded' : 'rejected';
            $note = isset($validated['note']) && trim((string) $validated['note']) !== '' ? mb_substr(trim((string) $validated['note']), 0, 500) : null;
            $meta = (is_array($tx->metadata) ? $tx->metadata : []) + ['refund_decision' => $approved ? 'approved' : 'rejected', 'refund_decided_by' => (int) $actor->id, 'refund_decided_at' => now()->utc()->toIso8601String()];
            if ($note !== null) {
                $meta['refund_decision_note'] = $note;
            }
            $tx->update(['refund_status' => $nextRefund, 'metadata' => $meta]);

            $oldSubStatus = $sub?->status;
            if ($sub !== null && $sub->status === SubscriptionState::RefundPending->value) {
                $sub->update(['status' => $approved ? SubscriptionState::Refunded->value : SubscriptionState::Active->value]);
            }

            AuditEvent::query()->create([
                'actor_id' => $actor->id, 'subject_type' => 'payment_transaction', 'subject_id' => (string) $tx->id,
                'action' => $approved ? 'admin.payment.refund_approved' : 'admin.payment.refund_rejected', 'purpose' => $purpose,
                'metadata' => ['user_id' => (int) $tx->user_id, 'subscription_id' => $tx->subscription_id !== null ? (int) $tx->subscription_id : null, 'old_refund_status' => 'requested', 'new_refund_status' => $nextRefund, 'old_subscription_status' => $oldSubStatus, 'new_subscription_status' => $sub?->status, 'note' => $note],
            ]);

            return ['payment' => self::serializePayment($tx->fresh()), 'message' => $approved ? __('admin.refund_approved') : __('admin.refund_rejected')];
        });
    }

    /** @return array<string, mixed> */
    public static function serializeUser(User $u): array
    {
        return ['id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'locale' => $u->locale, 'country' => $u->country, 'timezone' => $u->timezone, 'role' => $u->role, 'status' => $u->status, 'created_at' => $u->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public static function serializePayment(PaymentTransaction $t): array
    {
        return ['id' => (int) $t->id, 'user_id' => (int) $t->user_id, 'subscription_id' => $t->subscription_id !== null ? (int) $t->subscription_id : null, 'pricing_plan_id' => $t->pricing_plan_id !== null ? (int) $t->pricing_plan_id : null, 'market_code' => $t->market_code, 'provider' => $t->provider, 'status' => $t->status, 'amount_minor' => (int) $t->amount_minor, 'currency_code' => $t->currency_code, 'refund_status' => $t->refund_status, 'metadata' => $t->metadata, 'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String()];
    }

    /**
     * @param  Builder<Model>  $query
     * @return array<string, int>
     */
    private function countsBy(Builder $query, string $column): array
    {
        return $query->selectRaw("{$column}, COUNT(*) as aggregate")->groupBy($column)->pluck('aggregate', $column)->map(fn ($v): int => (int) $v)->all();
    }
}
