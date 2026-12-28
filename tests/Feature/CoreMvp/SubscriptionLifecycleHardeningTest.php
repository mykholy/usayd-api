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

final class SubscriptionLifecycleHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Accept-Language' => 'en'];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function seedPaidSubscription(User $user): array
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $p = Program::query()->create(['slug' => 'hifz', 'title_ar' => 'حفظ', 'title_en' => 'Hifz', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $plan = PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $p->id, 'code' => 'eg-hifz-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 50000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);
        $sub = Subscription::query()->create(['learner_id' => $user->id, 'program_id' => $p->id, 'plan_code' => 'eg-hifz-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 8, 'currency_code' => 'EGP', 'current_period_start' => now()->utc(), 'current_period_end' => now()->utc()->addMonth()]);
        $tx = PaymentTransaction::query()->create(['user_id' => $user->id, 'subscription_id' => $sub->id, 'pricing_plan_id' => $plan->id, 'market_code' => 'EG', 'provider' => 'sandbox', 'status' => 'succeeded', 'amount_minor' => 50000, 'currency_code' => 'EGP', 'metadata' => ['plan_code' => 'eg-hifz-8', 'lessons_per_month' => 8]]);

        return [$sub, $tx];
    }

    public function test_lifecycle_guards_sandbox_gate_plan_credits_and_audit_outbox(): void
    {
        $owner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        [$sub, $tx] = $this->seedPaidSubscription($owner);

        // Renew blocked when sandbox_enabled is false (no free credits exploit)
        config(['payments.sandbox_enabled' => false]);
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/renew", [], 'ren-off')->assertForbidden();
        $this->assertSame(8, $sub->fresh()->credits_remaining);

        // Cross-user mutations denied
        config(['payments.sandbox_enabled' => true]);
        $this->api($other, 'POST', "/api/v1/subscriptions/{$sub->id}/renew")->assertForbidden();
        $this->api($other, 'POST', "/api/v1/subscriptions/{$sub->id}/refund-request")->assertForbidden();
        $this->api($other, 'POST', "/api/v1/subscriptions/{$sub->id}/cancel")->assertForbidden();

        // Reason validation enforced (max 500)
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/cancel", ['reason' => str_repeat('a', 501)])->assertUnprocessable();

        // Renew adds actual plan lessons_per_month (8 -> 16)
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/renew", [], 'ren-ok')
            ->assertOk()
            ->assertJsonPath('data.credits_remaining', 16)
            ->assertJsonPath('data.refund_requested', false);

        // Refund request moves ACTIVE -> REFUND_PENDING; duplicates, cancel, renew rejected 409
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/refund-request", ['reason' => 'trial'], 'ref-ok')
            ->assertOk()
            ->assertJsonPath('data.status', SubscriptionState::RefundPending->value)
            ->assertJsonPath('data.refund_requested', true);
        $this->assertSame('requested', $tx->fresh()->refund_status);
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/refund-request", ['reason' => 'dup'], 'ref-dup')->assertConflict();
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/cancel", [], 'can-pend')->assertConflict();
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$sub->id}/renew", [], 'ren-pend')->assertConflict();

        // Unpaid active subscription cannot request refund; cancel works once and blocks subsequent renew/cancel
        $unpaid = Subscription::query()->create(['learner_id' => $owner->id, 'plan_code' => 'eg-hifz-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 2, 'currency_code' => 'EGP']);
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$unpaid->id}/refund-request", [], 'ref-unpaid')->assertConflict();
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$unpaid->id}/cancel", ['reason' => 'done'], 'can-ok')
            ->assertOk()
            ->assertJsonPath('data.status', SubscriptionState::Cancelled->value)
            ->assertJsonPath('data.refund_requested', false);
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$unpaid->id}/cancel", [], 'can-dup')->assertConflict();
        $this->api($owner, 'POST', "/api/v1/subscriptions/{$unpaid->id}/renew", [], 'ren-can')->assertConflict();

        foreach (['subscription.renew', 'subscription.refund_request', 'subscription.cancel'] as $action) {
            $this->assertTrue(AuditEvent::query()->where('action', $action)->exists(), "Missing audit: {$action}");
        }
        foreach (['subscription.renewed', 'payment.refund_requested', 'subscription.cancelled'] as $evt) {
            $this->assertTrue(OutboxMessage::query()->where('event_type', $evt)->exists(), "Missing outbox: {$evt}");
        }
    }
}
