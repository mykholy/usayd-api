<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\AuditEvent;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PaymentWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function postWebhook(string $provider, string $payload, array $extra = []): TestResponse
    {
        return $this->call('POST', "/api/v1/webhooks/payments/{$provider}", [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ACCEPT_LANGUAGE' => 'en',
        ], $extra), $payload);
    }

    private function seedTx(User $user): PaymentTransaction
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $p = Program::query()->create(['slug' => 'hifz', 'title_ar' => 'حفظ', 'title_en' => 'Hifz', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $plan = PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $p->id, 'code' => 'eg-hifz-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 50000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);

        return PaymentTransaction::query()->create([
            'user_id' => $user->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG',
            'provider' => 'sandbox', 'status' => 'pending', 'amount_minor' => 50000,
            'currency_code' => 'EGP', 'metadata' => ['plan_code' => 'eg-hifz-8', 'program_id' => $p->id, 'lessons_per_month' => 8],
        ]);
    }

    public function test_signature_replay_mismatch_and_state_transition_guards(): void
    {
        $user = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $tx = $this->seedTx($user);
        $secret = 'replay-secret-xyz';
        config(['payments.webhook_secret' => $secret, 'payments.webhook_tolerance_seconds' => 300, 'payments.webhook_require_timestamp' => false]);

        // Signature checked BEFORE JSON validation (no 422 oracle)
        $this->postWebhook('sandbox', '{bad-json', ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => 'bad'])->assertUnauthorized();

        $payload = json_encode(['event_id' => 'evt_ts_1', 'type' => 'payment.succeeded', 'transaction_id' => $tx->id], JSON_THROW_ON_ERROR);
        $staleTs = (string) (now()->utc()->timestamp - 600);
        $this->postWebhook('sandbox', $payload, ['HTTP_X_USAYD_WEBHOOK_TIMESTAMP' => $staleTs, 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', "{$staleTs}.{$payload}", $secret)])->assertUnauthorized();

        $freshTs = (string) now()->utc()->timestamp;
        $legacySig = hash_hmac('sha256', $payload, $secret);
        $this->postWebhook('sandbox', $payload, ['HTTP_X_USAYD_WEBHOOK_TIMESTAMP' => $freshTs, 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => $legacySig])->assertUnauthorized();

        // Provider, amount, and currency mismatches return 409 and record audit events
        $this->postWebhook('other_provider', $payload, ['HTTP_X_USAYD_WEBHOOK_TIMESTAMP' => $freshTs, 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', "{$freshTs}.{$payload}", $secret)])->assertConflict();
        $badAmt = json_encode(['event_id' => 'evt_amt', 'type' => 'payment.succeeded', 'transaction_id' => $tx->id, 'amount_minor' => 100], JSON_THROW_ON_ERROR);
        $this->postWebhook('sandbox', $badAmt, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $badAmt, $secret)])->assertConflict();
        $badCur = json_encode(['event_id' => 'evt_cur', 'type' => 'payment.succeeded', 'transaction_id' => $tx->id, 'currency_code' => 'USD'], JSON_THROW_ON_ERROR);
        $this->postWebhook('sandbox', $badCur, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $badCur, $secret)])->assertConflict();
        $this->assertSame(0, Subscription::query()->count());

        // Succeed once, reject tampered duplicate event_id, reject payment.failed after succeeded
        $subId = $this->postWebhook('sandbox', $payload, ['HTTP_X_USAYD_WEBHOOK_TIMESTAMP' => $freshTs, 'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', "{$freshTs}.{$payload}", $secret)])
            ->assertOk()->assertJsonPath('data.duplicate', false)->json('data.subscription_id');
        $tampered = json_encode(['event_id' => 'evt_ts_1', 'type' => 'payment.failed', 'transaction_id' => $tx->id], JSON_THROW_ON_ERROR);
        $this->postWebhook('sandbox', $tampered, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $tampered, $secret)])->assertConflict();
        $lateFail = json_encode(['event_id' => 'evt_late_fail', 'type' => 'payment.failed', 'transaction_id' => $tx->id], JSON_THROW_ON_ERROR);
        $this->postWebhook('sandbox', $lateFail, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $lateFail, $secret)])->assertConflict();

        // Refund webhook transitions transaction and subscription atomically
        $refund = json_encode(['event_id' => 'evt_ref_1', 'type' => 'payment.refunded', 'transaction_id' => $tx->id], JSON_THROW_ON_ERROR);
        $this->postWebhook('sandbox', $refund, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $refund, $secret)])->assertOk()->assertJsonPath('data.refund_status', 'refunded');
        $this->assertSame(SubscriptionState::Refunded->value, Subscription::query()->findOrFail($subId)->status);

        // Required timestamp flag rejects missing header
        config(['payments.webhook_require_timestamp' => true]);
        $this->postWebhook('sandbox', $payload, ['HTTP_X_USAYD_WEBHOOK_SIGNATURE' => $legacySig])->assertUnauthorized();

        foreach (['webhook.provider_mismatch', 'webhook.amount_mismatch', 'webhook.currency_mismatch', 'webhook.payload_mismatch', 'webhook.invalid_state'] as $action) {
            $this->assertTrue(AuditEvent::query()->where('action', $action)->exists(), "Missing audit event: {$action}");
        }
        $this->assertTrue(OutboxMessage::query()->where('event_type', 'payment.refunded')->exists());
    }
}
