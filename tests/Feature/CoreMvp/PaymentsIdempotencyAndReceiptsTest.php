<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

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

final class PaymentsIdempotencyAndReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idem = null, string $locale = 'en'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Accept-Language' => $locale];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    private function postWebhook(string $payload, string $secret): TestResponse
    {
        return $this->call('POST', '/api/v1/webhooks/payments/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_USAYD_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $payload, $secret),
        ], $payload);
    }

    private function seedCatalog(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => false]);
        $p = Program::query()->create(['slug' => 'hifz', 'title_ar' => 'حفظ', 'title_en' => 'Hifz', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $p->id, 'code' => 'eg-hifz-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 50000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);
        PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $p->id, 'code' => 'eg-hifz-12', 'name_ar' => 'خطة 12', 'name_en' => 'Plan 12', 'currency_code' => 'EGP', 'unit_amount_minor' => 70000, 'fraction_digits' => 2, 'lessons_per_month' => 12, 'billing_period' => 'monthly', 'is_active' => true]);
    }

    public function test_checkout_and_lifecycle_idempotency_edge_cases(): void
    {
        $this->seedCatalog();
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        config(['payments.sandbox_enabled' => false, 'payments.webhook_secret' => 'idem-secret-123']);

        // Failed 403 checkout must NOT poison the Idempotency-Key
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'shared-key-1')->assertForbidden();

        // Malformed key rejected cleanly with 400
        config(['payments.sandbox_enabled' => true]);
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8'], 'bad key with spaces')->assertBadRequest();

        // Retry with same key succeeds once enabled; replay returns identical tx with header
        $tx1 = $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'shared-key-1')
            ->assertCreated()->json('data.payment_id');
        $replay = $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'shared-key-1')
            ->assertCreated()->assertJsonPath('data.payment_id', $tx1);
        $this->assertSame('true', $replay->headers->get('Idempotent-Replayed'));

        // Same key + different body -> 422 IDEMPOTENCY_PAYLOAD_MISMATCH
        $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-12', 'market_code' => 'EG'], 'shared-key-1')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');

        // Same key for a different user creates an independent transaction (no cross-user replay)
        $tx2 = $this->api($l2, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'shared-key-1')
            ->assertCreated()->json('data.payment_id');
        $this->assertNotSame($tx1, $tx2);
        $this->assertSame(2, PaymentTransaction::query()->count());

        // PaymentTransaction hides idempotency_key from serialization and admin list
        $this->assertArrayNotHasKey('idempotency_key', PaymentTransaction::query()->findOrFail($tx1)->toArray());
        $adminPayments = $this->api($admin, 'GET', '/api/v1/admin/payments')->assertOk()->json('data');
        foreach ($adminPayments as $row) {
            $this->assertArrayNotHasKey('idempotency_key', $row);
        }
    }

    public function test_own_payments_receipt_and_credit_history_with_rbac_and_localization(): void
    {
        $this->seedCatalog();
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        config(['payments.sandbox_enabled' => true, 'payments.webhook_secret' => 'rcpt-secret-123']);

        $txId = $this->api($l1, 'POST', '/api/v1/payments/checkout', ['plan_code' => 'eg-hifz-8', 'market_code' => 'EG'], 'rcpt-chk-1')
            ->assertCreated()->json('data.payment_id');

        // Pending payment cannot issue a receipt (409 localized AR/EN)
        $this->api($l1, 'GET', "/api/v1/payments/{$txId}/receipt", [], null, 'en')->assertConflict();
        $arConflict = $this->api($l1, 'GET', "/api/v1/payments/{$txId}/receipt", [], null, 'ar')->assertConflict();
        $this->assertStringContainsString('المكتملة بنجاح', (string) $arConflict->json('detail'));

        // Activate subscription via signed webhook
        $subId = $this->postWebhook(json_encode(['event_id' => 'evt_rcpt_1', 'type' => 'payment.succeeded', 'transaction_id' => $txId], JSON_THROW_ON_ERROR), 'rcpt-secret-123')
            ->assertOk()->json('data.subscription_id');

        // Own payments list strictly scoped, filterable, hides secrets
        $this->api($l1, 'GET', '/api/v1/me/payments?status=succeeded')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.payment_id', $txId);
        $this->api($l1, 'GET', '/api/v1/me/payments?status=failed')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($l2, 'GET', '/api/v1/me/payments')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertArrayNotHasKey('idempotency_key', $this->api($l1, 'GET', '/api/v1/me/payments')->json('data.0'));

        // Receipt for succeeded payment: owner & admin allowed, cross-user 403, missing/bad 404
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/payments/{$txId}/receipt")->assertUnauthorized();
        $this->api($l2, 'GET', "/api/v1/payments/{$txId}/receipt")->assertForbidden();
        $this->api($l1, 'GET', '/api/v1/payments/not-int/receipt')->assertNotFound();
        $receipt = $this->api($l1, 'GET', "/api/v1/payments/{$txId}/receipt")
            ->assertOk()
            ->assertJsonPath('data.receipt_number', sprintf('USYD-RCPT-%08d', $txId))
            ->assertJsonPath('data.is_sandbox', true)
            ->assertJsonPath('data.subtotal_minor', 50000)
            ->assertJsonPath('data.discount_minor', 0)
            ->assertJsonPath('data.tax_minor', 0)
            ->assertJsonPath('data.total_minor', 50000)
            ->assertJsonPath('data.refunded_at', null);
        $this->assertNotNull($receipt->json('data.paid_at'));
        $this->api($admin, 'GET', "/api/v1/payments/{$txId}/receipt")->assertOk();

        // Idempotent renew & refund-request replay cleanly; credit history exposes immutable trail
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/renew", [], 'idem-ren-1')->assertOk()->assertJsonPath('data.credits_remaining', 16);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/renew", [], 'idem-ren-1')->assertOk()->assertJsonPath('data.credits_remaining', 16);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/refund-request", ['reason' => 'change-of-plan'], 'idem-ref-1')->assertOk()->assertJsonPath('data.status', SubscriptionState::RefundPending->value);
        $this->api($l1, 'POST', "/api/v1/subscriptions/{$subId}/refund-request", ['reason' => 'change-of-plan'], 'idem-ref-1')->assertOk()->assertJsonPath('data.status', SubscriptionState::RefundPending->value);

        $this->postWebhook(json_encode(['event_id' => 'evt_rcpt_ref', 'type' => 'payment.refunded', 'transaction_id' => $txId], JSON_THROW_ON_ERROR), 'rcpt-secret-123')->assertOk();
        $refundedReceipt = $this->api($l1, 'GET', "/api/v1/payments/{$txId}/receipt")->assertOk()->assertJsonPath('data.refund_status', 'refunded');
        $this->assertNotNull($refundedReceipt->json('data.refunded_at'));

        // Credit history RBAC & contents
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/subscriptions/{$subId}/credit-history")->assertUnauthorized();
        $this->api($l2, 'GET', "/api/v1/subscriptions/{$subId}/credit-history")->assertForbidden();
        $this->api($l1, 'GET', '/api/v1/subscriptions/bad-id/credit-history')->assertNotFound();
        $actions = collect($this->api($l1, 'GET', "/api/v1/subscriptions/{$subId}/credit-history")->assertOk()->json('data.events'))->pluck('action')->all();
        $this->assertContains('webhook.payment.succeeded', $actions);
        $this->assertContains('subscription.renew', $actions);
        $this->assertContains('subscription.refund_request', $actions);
        $this->assertContains('webhook.payment.refunded', $actions);
        $this->api($admin, 'GET', "/api/v1/subscriptions/{$subId}/credit-history")->assertOk();
        $this->assertSame(SubscriptionState::Refunded->value, Subscription::query()->findOrFail($subId)->status);
    }
}
