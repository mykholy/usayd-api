<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AdminListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json('GET', $uri, [], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    public function test_admin_list_endpoints_support_filters_search_and_hide_payment_idempotency_key(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'name' => 'Root Admin']);
        $suspended = User::factory()->create(['role' => 'learner', 'status' => 'suspended', 'name' => 'Zayd Suspended', 'email' => 'zayd@example.com', 'country' => 'EG']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'name' => 'Ustadh Ali', 'email' => 'ali@example.com']);

        // Users filters: status + q + extra profile fields
        $this->api($admin, '/api/v1/admin/users?status=suspended&q=zayd')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.email', 'zayd@example.com')
            ->assertJsonPath('data.0.country', 'EG');

        // Programs filters: is_published + search
        $prog1 = Program::query()->create([
            'slug' => 'tajweed-101', 'title_ar' => 'تجويد', 'title_en' => 'Tajweed Foundations',
            'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D',
            'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true, 'sort_order' => 1,
        ]);
        Program::query()->create([
            'slug' => 'draft-prog', 'title_ar' => 'مسودة', 'title_en' => 'Draft Course',
            'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D',
            'level' => 'advanced', 'audience' => 'adult', 'duration_minutes' => 60, 'is_published' => false, 'sort_order' => 2,
        ]);
        $this->api($admin, '/api/v1/admin/programs?is_published=1&search=Tajweed')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', 'tajweed-101');

        // Pricing plans filters: market_code + is_active + search
        $plan = PricingPlan::query()->create([
            'market_code' => 'EG', 'program_id' => $prog1->id, 'code' => 'eg-tajweed-8',
            'name_ar' => 'باقة 8', 'name_en' => 'Egypt 8 Lessons', 'currency_code' => 'EGP',
            'unit_amount_minor' => 80000, 'fraction_digits' => 2, 'lessons_per_month' => 8,
            'billing_period' => 'monthly', 'is_active' => true,
        ]);
        $this->api($admin, '/api/v1/admin/pricing-plans?market_code=eg&is_active=1&q=tajweed')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'eg-tajweed-8');

        // Teachers filters: is_published + search
        TeacherProfile::query()->create([
            'user_id' => $teacher->id, 'display_name_ar' => 'أستاذ علي', 'display_name_en' => 'Ustadh Ali',
            'languages' => ['ar'], 'is_published' => true,
        ]);
        $this->api($admin, '/api/v1/admin/teachers?is_published=1&search=Ali')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.display_name_en', 'Ustadh Ali');

        // Payments filters: refund_status + explicit projection hiding idempotency_key
        PaymentTransaction::query()->create([
            'user_id' => $suspended->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG',
            'provider' => 'sandbox', 'status' => 'succeeded', 'amount_minor' => 80000, 'currency_code' => 'EGP',
            'idempotency_key' => 'never-expose-this-key', 'refund_status' => 'requested',
        ]);
        $this->api($admin, '/api/v1/admin/payments?refund_status=requested&market_code=eg')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.refund_status', 'requested')
            ->assertJsonMissingPath('data.0.idempotency_key');

        // Audit events filters: subject_id + search
        AuditEvent::query()->create([
            'actor_id' => $admin->id, 'subject_type' => 'payment_transaction', 'subject_id' => '99',
            'action' => 'admin.payment.refund_approved', 'purpose' => 'Outage compensation',
        ]);
        $this->api($admin, '/api/v1/admin/audit-events?subject_id=99&search=Outage')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.subject_id', '99');
    }
}
