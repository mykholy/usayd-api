<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AdminOperationsCrudTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $reason = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($reason !== null) {
            $headers['X-Audit-Reason'] = $reason;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    public function test_admin_crud_enforces_role_and_mandatory_audit_reason(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        // Non-admin rejected with 403 on all reads & mutations
        foreach (['users', 'programs', 'pricing-plans', 'teachers', 'bookings', 'subscriptions', 'payments', 'reports'] as $res) {
            $this->api($learner, 'GET', "/api/v1/admin/{$res}")->assertForbidden();
        }

        // Missing reason returns 403
        $programPayload = ['slug' => 'adm-prog', 'title_ar' => 'ب', 'title_en' => 'P', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45];
        $this->api($admin, 'POST', '/api/v1/admin/programs', $programPayload)->assertForbidden();

        // With reason: create/update program, plan, teacher
        $pid = $this->api($admin, 'POST', '/api/v1/admin/programs', $programPayload, 'Launch pilot')->assertCreated()->json('data.id');
        $this->api($admin, 'PUT', "/api/v1/admin/programs/{$pid}", ['is_published' => true], 'Publish pilot')->assertOk()->assertJsonPath('data.is_published', true);

        $planId = $this->api($admin, 'POST', '/api/v1/admin/pricing-plans', ['market_code' => 'EG', 'program_id' => $pid, 'code' => 'eg-adm-4', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 40000, 'fraction_digits' => 2, 'lessons_per_month' => 4], 'Seed plan')->assertCreated()->json('data.id');
        $this->api($admin, 'PUT', "/api/v1/admin/pricing-plans/{$planId}", ['is_active' => true], 'Activate plan')->assertOk()->assertJsonPath('data.is_active', true);

        $tid = $this->api($admin, 'POST', '/api/v1/admin/teachers', ['user_id' => $teacher->id, 'display_name_ar' => 'معلم', 'display_name_en' => 'Teacher', 'languages' => ['ar', 'en']], 'Onboard teacher')->assertCreated()->json('data.id');
        $this->api($admin, 'PUT', "/api/v1/admin/teachers/{$tid}", ['is_published' => true], 'Publish teacher')->assertOk()->assertJsonPath('data.is_published', true);

        $this->api($admin, 'GET', '/api/v1/admin/users?role=learner')->assertOk()->assertJsonPath('meta.total', 1);
        foreach (['bookings', 'subscriptions', 'payments', 'reports'] as $res) {
            $this->api($admin, 'GET', "/api/v1/admin/{$res}")->assertOk()->assertJsonPath('meta.total', 0);
        }
    }
}
