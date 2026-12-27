<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PaymentsSandboxWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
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

    public function test_sandbox_checkout_disabled_by_default_and_webhook_lifecycle(): void
    {
        $this->seedPlan();
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);

        config(['payments.sandbox_enabled' => false, 'payments.webhook_secret' => 'test-secret-123']);
        $this->api($l1, 'POST', '/api/v1/me/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'])->assertForbidden();

        config(['payments.sandbox_enabled' => true]);
        $txId = $this->api($l1, 'POST', '/api/v1/me/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'chk-1')->assertCreated()->json('data.transaction_id');

        $payload = json_encode(['event_id' => 'evt_1', 'type' => 'payment.succeeded', 'transaction_id' => $txId], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $payload)->assertUnauthorized();
        $this->call('POST', '/api/v1/webhooks/payments/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => 'bad'], $payload)->assertUnauthorized();

        $sig = hash_hmac('sha256', $payload, 'test-secret-123');
        $subId = $this->call('POST', '/api/v1/webhooks/payments/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => $sig], $payload)->assertOk()->assertJsonPath('data.duplicate', false)->json('data.subscription_id');
        $this->assertSame(SubscriptionState::Active->value, Subscription::query()->findOrFail($subId)->status);

        // Replay same event_id -> duplicate true, no second subscription
        $this->call('POST', '/api/v1/webhooks/payments/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => $sig], $payload)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame(1, Subscription::query()->count());

        // Cross-user forbidden; owner renew, refund-request, cancel
        $this->api($l2, 'POST', "/api/v1/subscriptions/{$subId}/cancel")->assertForbidden();
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/renew", [], 'ren-1')->assertOk()->assertJsonPath('data.credits_remaining', 12);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/refund-request", ['reason' => 'trial'], 'ref-1')->assertOk()->assertJsonPath('data.refund_requested', true);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/cancel", ['reason' => 'done'], 'can-1')->assertOk()->assertJsonPath('data.status', SubscriptionState::Cancelled->value);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/cancel")->assertConflict();
    }
}
