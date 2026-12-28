<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Contracts\SubscriptionCreditPort;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PaymentsCheckoutAndStatusTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
        ];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function seedPlan(): PricingPlan
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $p = Program::query()->create(['slug' => 'hifz', 'title_ar' => 'حفظ', 'title_en' => 'Hifz', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);

        return PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $p->id, 'code' => 'eg-hifz-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 50000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);
    }

    public function test_checkout_alias_status_authorization_and_localized_errors(): void
    {
        $this->seedPlan();
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        config(['payments.sandbox_enabled' => false]);
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'])->assertForbidden();
        $arResp = $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], null, 'ar')->assertForbidden();
        $this->assertStringContainsString('المدفوعات التجريبية', (string) $arResp->json('detail'));

        config(['payments.sandbox_enabled' => true]);
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'amount_minor' => 1])->assertUnprocessable();
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'currency_code' => 'USD'])->assertUnprocessable();

        $txId = $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'chk-alias-1')
            ->assertCreated()
            ->assertJsonPath('data.amount_minor', 50000)
            ->assertJsonPath('data.currency_code', 'EGP')
            ->json('data.payment_id');

        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'chk-alias-1')
            ->assertCreated()
            ->assertJsonPath('data.payment_id', $txId);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/payments/{$txId}")->assertUnauthorized();
        $this->api($l2, 'GET', "/api/v1/payments/{$txId}")->assertForbidden();
        $this->api($l1, 'GET', '/api/v1/payments/bad-id')->assertNotFound();
        $this->api($l1, 'GET', '/api/v1/payments/999999')->assertNotFound();

        $show = $this->api($l1, 'GET', "/api/v1/payments/{$txId}")
            ->assertOk()
            ->assertJsonPath('data.payment_id', $txId)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.plan_code', 'eg-hifz-8');
        $this->assertArrayNotHasKey('idempotency_key', $show->json('data'));
        $this->assertArrayNotHasKey('metadata', $show->json('data'));
        $this->api($admin, 'GET', "/api/v1/payments/{$txId}")->assertOk()->assertJsonPath('data.user_id', $l1->id);

        $this->assertTrue(AuditEvent::query()->where('action', 'payment.sandbox_checkout_created')->exists());
    }

    public function test_subscription_credit_port_lock_and_restore_contract(): void
    {
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $active = Subscription::query()->create(['learner_id' => $l1->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 3, 'currency_code' => 'EGP']);
        $cancelled = Subscription::query()->create(['learner_id' => $l1->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Cancelled->value, 'credits_remaining' => 1, 'currency_code' => 'EGP']);

        $port = $this->app->make(SubscriptionCreditPort::class);
        DB::transaction(function () use ($port, $active, $cancelled, $l1, $l2): void {
            $this->assertFalse($port->lockAndRestoreOneCredit($active->id, $l2->id));
            $this->assertFalse($port->lockAndRestoreOneCredit($cancelled->id, $l1->id));
            $this->assertTrue($port->lockAndRestoreOneCredit($active->id, $l1->id));
        });

        $this->assertSame(4, $active->fresh()->credits_remaining);
        $this->assertSame(1, $cancelled->fresh()->credits_remaining);
    }
}
