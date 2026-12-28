<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\FeatureFlag;
use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AdminOperationsExtendedTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $reason = null, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
        ];
        if ($reason !== null) {
            $headers['X-Audit-Reason'] = $reason;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    public function test_new_admin_endpoints_enforce_401_and_403_rbac(): void
    {
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        $endpoints = [
            ['GET', '/api/v1/admin/summary', []],
            ['GET', '/api/v1/admin/roles', []],
            ['PATCH', "/api/v1/admin/users/{$learner->id}", ['status' => 'suspended']],
            ['PATCH', '/api/v1/admin/subscriptions/1', ['credits_delta' => 2]],
            ['POST', '/api/v1/admin/payments/1/refund-decision', ['decision' => 'approve']],
        ];

        foreach ($endpoints as [$method, $uri, $payload]) {
            $this->app['auth']->forgetGuards();
            $this->json($method, $uri, $payload, ['Accept' => 'application/json'])->assertUnauthorized();
            $this->api($learner, $method, $uri, $payload, 'Attempt by learner')->assertForbidden();
            $this->api($teacher, $method, $uri, $payload, 'Attempt by teacher')->assertForbidden();
        }
    }

    public function test_admin_summary_and_localized_roles_endpoints(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        $program = Program::query()->create([
            'slug' => 'quran-pilot', 'title_ar' => 'برنامج القرآن', 'title_en' => 'Quran Program',
            'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Description',
            'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true, 'sort_order' => 1,
        ]);
        $plan = PricingPlan::query()->create([
            'market_code' => 'EG', 'program_id' => $program->id, 'code' => 'eg-4',
            'name_ar' => 'باقة 4', 'name_en' => 'Plan 4', 'currency_code' => 'EGP',
            'unit_amount_minor' => 40000, 'fraction_digits' => 2, 'lessons_per_month' => 4,
            'billing_period' => 'monthly', 'is_active' => true,
        ]);
        TeacherProfile::query()->create([
            'user_id' => $teacher->id, 'display_name_ar' => 'الشيخ أحمد', 'display_name_en' => 'Sheikh Ahmad',
            'languages' => ['ar', 'en'], 'is_published' => true,
        ]);
        $slot = AvailabilitySlot::query()->create([
            'teacher_id' => $teacher->id, 'program_id' => $program->id,
            'starts_at' => now()->utc()->addDays(2), 'ends_at' => now()->utc()->addDays(2)->addMinutes(45),
            'status' => 'reserved',
        ]);
        $sub = Subscription::query()->create([
            'learner_id' => $learner->id, 'program_id' => $program->id, 'plan_code' => 'eg-4',
            'status' => SubscriptionState::Active->value, 'credits_remaining' => 4, 'currency_code' => 'EGP',
            'current_period_start' => now()->utc(), 'current_period_end' => now()->utc()->addMonth(),
        ]);
        $booking = Booking::query()->create([
            'learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id,
            'program_id' => $program->id, 'subscription_id' => $sub->id,
            'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'status' => 'confirmed',
        ]);
        PaymentTransaction::query()->create([
            'user_id' => $learner->id, 'subscription_id' => $sub->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG',
            'provider' => 'sandbox', 'status' => 'succeeded', 'amount_minor' => 40000, 'currency_code' => 'EGP',
            'idempotency_key' => 'pay-1', 'refund_status' => 'requested',
        ]);
        LessonReport::query()->create([
            'booking_id' => $booking->id, 'teacher_id' => $teacher->id, 'learner_id' => $learner->id,
            'summary' => 'Good progress', 'attendance_status' => 'present', 'status' => 'published',
        ]);
        FeatureFlag::query()->create(['key' => 'pilot_banner', 'name' => 'Pilot Banner', 'description' => 'Banner', 'is_enabled' => true]);

        $this->api($admin, 'GET', '/api/v1/admin/summary')->assertOk()
            ->assertJsonPath('data.users.total', 3)
            ->assertJsonPath('data.users.by_role.learner', 1)
            ->assertJsonPath('data.teachers.published', 1)
            ->assertJsonPath('data.programs.published', 1)
            ->assertJsonPath('data.pricing_plans.active', 1)
            ->assertJsonPath('data.bookings.upcoming_7d', 1)
            ->assertJsonPath('data.subscriptions.active', 1)
            ->assertJsonPath('data.payments.refund_requested', 1)
            ->assertJsonPath('data.reports.published', 1)
            ->assertJsonPath('data.feature_flags.enabled', 1);

        $this->api($admin, 'GET', '/api/v1/admin/roles', [], null, 'en')->assertOk()
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0.role', 'learner')
            ->assertJsonPath('data.0.label', 'Learner')
            ->assertJsonPath('data.0.users_count', 1);

        $this->api($admin, 'GET', '/api/v1/admin/roles', [], null, 'ar')->assertOk()
            ->assertJsonPath('data.0.label', 'متعلم');
    }

    public function test_admin_user_mutation_enforces_reason_non_self_and_token_revocation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $learnerToken = $learner->createToken('mobile', ['access-api'])->plainTextToken;

        $this->api($admin, 'PATCH', "/api/v1/admin/users/{$learner->id}", ['status' => 'suspended'])->assertForbidden();
        $this->api($admin, 'PATCH', "/api/v1/admin/users/{$learner->id}", [], 'Empty test')->assertUnprocessable();

        $this->api($admin, 'PATCH', "/api/v1/admin/users/{$admin->id}", ['status' => 'suspended'], 'Self suspend attempt', 'ar')
            ->assertForbidden()
            ->assertJsonPath('detail', __('admin.self_modification_forbidden', [], 'ar'));

        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'subject_type' => 'user', 'subject_id' => (string) $admin->id,
            'action' => 'admin.user.self_modification_denied', 'purpose' => 'Self suspend attempt',
        ]);

        $this->api($admin, 'PATCH', "/api/v1/admin/users/{$admin->id}", ['role' => 'learner'], 'Self demote')->assertForbidden();

        $this->api($admin, 'PATCH', "/api/v1/admin/users/{$learner->id}", ['status' => 'suspended', 'role' => 'support'], 'Policy review')
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.role', 'support');

        $this->assertSame(0, $learner->tokens()->count());
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'subject_type' => 'user', 'subject_id' => (string) $learner->id,
            'action' => 'admin.user.updated', 'purpose' => 'Policy review',
        ]);

        $this->app['auth']->forgetGuards();
        $this->json('GET', '/api/v1/me', [], ['Authorization' => "Bearer {$learnerToken}", 'Accept' => 'application/json'])->assertUnauthorized();
        $this->api($admin, 'PATCH', '/api/v1/admin/users/999999', ['status' => 'active'], 'Check 404')->assertNotFound();
    }

    public function test_admin_subscription_mutation_and_refund_decision_workflows(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $plan = PricingPlan::query()->create([
            'market_code' => 'EG', 'code' => 'eg-4', 'name_ar' => 'باقة 4', 'name_en' => 'Plan 4',
            'currency_code' => 'EGP', 'unit_amount_minor' => 40000, 'fraction_digits' => 2,
            'lessons_per_month' => 4, 'billing_period' => 'monthly', 'is_active' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $sub = Subscription::query()->create([
            'learner_id' => $learner->id, 'plan_code' => 'eg-4', 'status' => SubscriptionState::Active->value,
            'credits_remaining' => 3, 'currency_code' => 'EGP',
            'current_period_start' => now()->utc(), 'current_period_end' => now()->utc()->addMonth(),
        ]);

        $this->api($admin, 'PATCH', "/api/v1/admin/subscriptions/{$sub->id}", ['credits_delta' => 2])->assertForbidden();
        $this->api($admin, 'PATCH', "/api/v1/admin/subscriptions/{$sub->id}", ['credits_delta' => -5], 'Too low')->assertConflict();
        $this->api($admin, 'PATCH', "/api/v1/admin/subscriptions/{$sub->id}", ['status' => SubscriptionState::Suspended->value, 'credits_delta' => 2], 'Courtesy credit')
            ->assertOk()
            ->assertJsonPath('data.status', SubscriptionState::Suspended->value)
            ->assertJsonPath('data.credits_remaining', 5);

        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'subject_type' => 'subscription', 'subject_id' => (string) $sub->id,
            'action' => 'admin.subscription.updated', 'purpose' => 'Courtesy credit',
        ]);

        $sub->update(['status' => SubscriptionState::RefundPending->value]);
        $txApprove = PaymentTransaction::query()->create([
            'user_id' => $learner->id, 'subscription_id' => $sub->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG',
            'provider' => 'sandbox', 'status' => 'succeeded', 'amount_minor' => 40000, 'currency_code' => 'EGP',
            'idempotency_key' => 'pay-2', 'refund_status' => 'requested',
        ]);

        $this->api($admin, 'POST', "/api/v1/admin/payments/{$txApprove->id}/refund-decision", ['decision' => 'approve'])->assertForbidden();
        $this->api($admin, 'POST', "/api/v1/admin/payments/{$txApprove->id}/refund-decision", ['decision' => 'approve', 'note' => 'Verified outage'], 'Approve refund')
            ->assertOk()
            ->assertJsonPath('data.refund_status', 'refunded')
            ->assertJsonMissingPath('data.idempotency_key');

        $this->assertSame(SubscriptionState::Refunded->value, $sub->fresh()->status);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'subject_type' => 'payment_transaction', 'subject_id' => (string) $txApprove->id,
            'action' => 'admin.payment.refund_approved', 'purpose' => 'Approve refund',
        ]);
        $this->api($admin, 'POST', "/api/v1/admin/payments/{$txApprove->id}/refund-decision", ['decision' => 'reject'], 'Duplicate decision')->assertConflict();

        $sub2 = Subscription::query()->create([
            'learner_id' => $learner->id, 'plan_code' => 'eg-4', 'status' => SubscriptionState::RefundPending->value,
            'credits_remaining' => 1, 'currency_code' => 'EGP',
            'current_period_start' => now()->utc(), 'current_period_end' => now()->utc()->addMonth(),
        ]);
        $txReject = PaymentTransaction::query()->create([
            'user_id' => $learner->id, 'subscription_id' => $sub2->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG',
            'provider' => 'sandbox', 'status' => 'succeeded', 'amount_minor' => 40000, 'currency_code' => 'EGP',
            'idempotency_key' => 'pay-3', 'refund_status' => 'requested',
        ]);

        $this->api($admin, 'POST', "/api/v1/admin/payments/{$txReject->id}/refund-decision", ['decision' => 'reject', 'note' => 'Lessons already consumed'], 'Reject refund')
            ->assertOk()
            ->assertJsonPath('data.refund_status', 'rejected');

        $this->assertSame(SubscriptionState::Active->value, $sub2->fresh()->status);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id,
            'subject_type' => 'payment_transaction',
            'subject_id' => (string) $txReject->id,
            'action' => 'admin.payment.refund_rejected',
        ]);
    }
}
