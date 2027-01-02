<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AdminTeacherVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, string $status = 'active', string $email = ''): User
    {
        return User::factory()->create([
            'email' => $email !== '' ? $email : "{$role}-".uniqid().'@example.invalid',
            'role' => $role,
            'status' => $status,
        ]);
    }

    public function test_unauthenticated_and_non_admin_actors_are_denied(): void
    {
        $teacherUser = $this->makeUser(UserRole::TEACHER->value);
        $profile = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'display_name_ar' => 'أحمد',
            'display_name_en' => 'Ahmad',
            'languages' => ['ar'],
            'is_published' => true,
        ]);

        $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify", [], ['X-Audit-Reason' => 'Test'])
            ->assertStatus(401);

        Sanctum::actingAs($this->makeUser(UserRole::LEARNER->value), ['access-api']);
        $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify", [], ['X-Audit-Reason' => 'Test'])
            ->assertStatus(403);

        Sanctum::actingAs($teacherUser, ['access-api']);
        $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify", [], ['X-Audit-Reason' => 'Test'])
            ->assertStatus(403);
        $this->postJson("/api/v1/admin/teachers/{$profile->id}/revoke-verification", [], ['X-Audit-Reason' => 'Test'])
            ->assertStatus(403);
    }

    public function test_missing_audit_reason_is_rejected_and_not_found_returns_404(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN->value);
        $teacherUser = $this->makeUser(UserRole::TEACHER->value);
        $profile = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'display_name_ar' => 'أحمد',
            'display_name_en' => 'Ahmad',
            'languages' => ['ar'],
            'is_published' => true,
        ]);

        Sanctum::actingAs($admin, ['access-api']);
        $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify")
            ->assertStatus(403);
        $this->postJson('/api/v1/admin/teachers/999999/verify', [], ['X-Audit-Reason' => 'Missing check'])
            ->assertStatus(404);
        $this->postJson('/api/v1/admin/teachers/not-a-number/verify', [], ['X-Audit-Reason' => 'Invalid id'])
            ->assertStatus(404);
    }

    public function test_suspended_or_non_teacher_backing_user_cannot_be_verified_bilingual(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN->value);
        $suspendedTeacher = $this->makeUser(UserRole::TEACHER->value, 'suspended');
        $profile = TeacherProfile::query()->create([
            'user_id' => $suspendedTeacher->id,
            'display_name_ar' => 'موقوف',
            'display_name_en' => 'Suspended',
            'languages' => ['ar'],
            'is_published' => true,
        ]);

        Sanctum::actingAs($admin, ['access-api']);
        $en = $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify", [], ['X-Audit-Reason' => 'Check', 'Accept-Language' => 'en'])
            ->assertStatus(409)
            ->json();
        $this->assertStringContainsString('active', strtolower((string) ($en['detail'] ?? $en['message'] ?? json_encode($en))));

        $ar = $this->postJson("/api/v1/admin/teachers/{$profile->id}/verify", [], ['X-Audit-Reason' => 'تحقق', 'Accept-Language' => 'ar'])
            ->assertStatus(409)
            ->json();
        $this->assertStringContainsString('نشط', (string) ($ar['detail'] ?? $ar['message'] ?? json_encode($ar)));
        $this->assertNull($profile->fresh()->verified_at);
    }

    public function test_full_teacher_creation_verification_discovery_booking_and_revocation_lifecycle(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN->value);
        $teacherUser = $this->makeUser(UserRole::TEACHER->value);
        $learner = $this->makeUser(UserRole::LEARNER->value);

        $market = Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $program = Program::query()->create([
            'slug' => 'verify-flow', 'title_ar' => 'تجويد', 'title_en' => 'Tajweed',
            'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Desc',
            'level' => 'beginner', 'audience' => 'adults', 'duration_minutes' => 45, 'is_published' => true,
        ]);
        $plan = PricingPlan::query()->create([
            'market_code' => $market->code, 'program_id' => $program->id, 'code' => 'VERIFY_PLAN',
            'name_ar' => 'باقة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 50000,
            'fraction_digits' => 2, 'lessons_per_month' => 4, 'billing_period' => 'monthly', 'is_active' => true,
        ]);
        $sub = Subscription::query()->create([
            'learner_id' => $learner->id,
            'program_id' => $program->id,
            'plan_code' => $plan->code,
            'currency_code' => 'EGP',
            'status' => SubscriptionState::Active->value,
            'credits_remaining' => 4,
            'current_period_start' => now()->utc()->subDay(),
            'current_period_end' => now()->utc()->addMonth(),
        ]);

        // 1. Admin creates published (but unverified) teacher via API (no direct DB update!)
        Sanctum::actingAs($admin, ['access-api']);
        $createRes = $this->postJson('/api/v1/admin/teachers', [
            'user_id' => $teacherUser->id,
            'display_name_ar' => 'الشيخ الموثق',
            'display_name_en' => 'Sheikh Verified',
            'languages' => ['ar', 'en'],
            'is_published' => true,
        ], ['X-Audit-Reason' => 'Onboard teacher'])->assertStatus(201);
        $profileId = (int) $createRes->json('data.id');
        $this->assertFalse((bool) $createRes->json('data.is_verified'));
        $this->assertSame('active', $createRes->json('data.user_status'));

        // 2. Teacher creates slot
        Sanctum::actingAs($teacherUser, ['access-api']);
        $slotRes = $this->postJson('/api/v1/teacher/availability', [
            'starts_at' => now()->utc()->addHours(4)->toIso8601String(),
            'ends_at' => now()->utc()->addHours(5)->toIso8601String(),
            'program_id' => $program->id,
        ])->assertStatus(201);
        $slotId = (int) $slotRes->json('data.id');

        // 3. Before verification: hidden from public directory and availability
        $this->getJson('/api/v1/teachers')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($learner, ['access-api']);
        $this->getJson("/api/v1/teachers/{$teacherUser->id}/availability")->assertStatus(404);

        // 4. Filter admin list by unverified
        Sanctum::actingAs($admin, ['access-api']);
        $this->getJson('/api/v1/admin/teachers?verification_status=unverified')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/teachers?verification_status=verified')
            ->assertOk()->assertJsonCount(0, 'data');

        // 5. Admin verifies teacher -> server-generated verified_at + audit event
        $verifyRes = $this->postJson("/api/v1/admin/teachers/{$profileId}/verify", [
            'verified_at' => '1999-01-01T00:00:00Z', // Must be ignored
        ], ['X-Audit-Reason' => 'Credentials approved'])->assertOk();
        $this->assertTrue((bool) $verifyRes->json('data.is_verified'));
        $this->assertNotSame('1999-01-01T00:00:00Z', $verifyRes->json('data.verified_at'));
        $this->assertTrue(AuditEvent::query()->where('action', 'admin.teacher.verified')->where('subject_id', (string) $profileId)->exists());

        // 6. Filter admin list by verified
        $this->getJson('/api/v1/admin/teachers?verification_status=verified')
            ->assertOk()->assertJsonCount(1, 'data');

        // 7. After verification: visible in directory, availability 200, learner books slot 201
        $this->getJson('/api/v1/teachers')->assertOk()->assertJsonCount(1, 'data');
        Sanctum::actingAs($learner, ['access-api']);
        $this->getJson("/api/v1/teachers/{$teacherUser->id}/availability")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/bookings', ['slot_id' => $slotId, 'subscription_id' => $sub->id], ['Idempotency-Key' => 'verify-book-'.uniqid()])
            ->assertStatus(201);

        // 8. Admin revokes verification -> hidden again + audit event
        Sanctum::actingAs($admin, ['access-api']);
        $this->postJson("/api/v1/admin/teachers/{$profileId}/revoke-verification", [], ['X-Audit-Reason' => 'Periodic review'])
            ->assertOk()->assertJsonPath('data.is_verified', false);
        $this->assertTrue(AuditEvent::query()->where('action', 'admin.teacher.verification_revoked')->where('subject_id', (string) $profileId)->exists());
        $this->getJson('/api/v1/teachers')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($learner, ['access-api']);
        $this->getJson("/api/v1/teachers/{$teacherUser->id}/availability")->assertStatus(404);
    }
}
