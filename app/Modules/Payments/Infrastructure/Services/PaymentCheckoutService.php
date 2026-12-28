<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Services;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Support\Database\ResilientTransaction;

final readonly class PaymentCheckoutService
{
    public function __construct(private PricingPlanQuoteReader $plans) {}

    /** @return array<string, mixed> */
    public function createSandboxCheckout(User $user, string $planCode, ?string $marketCode, string $provider, ?string $idempotencyKey): array
    {
        if (! config('payments.sandbox_enabled', false)) {
            throw ApiException::forbidden(__('payments.sandbox_disabled'));
        }

        $plan = $this->plans->findActivePlanForCheckout($planCode, $marketCode);
        if ($plan === null) {
            throw ApiException::notFound(__('payments.payment_plan_unavailable'));
        }

        $tx = ResilientTransaction::run(function () use ($user, $plan, $provider, $idempotencyKey): PaymentTransaction {
            $tx = PaymentTransaction::query()->create([
                'user_id' => $user->id,
                'pricing_plan_id' => $plan['id'],
                'market_code' => $plan['market_code'],
                'provider' => $provider,
                'status' => 'pending',
                'amount_minor' => $plan['unit_amount_minor'],
                'currency_code' => $plan['currency_code'],
                'idempotency_key' => $idempotencyKey,
                'metadata' => [
                    'plan_code' => $plan['code'],
                    'program_id' => $plan['program_id'],
                    'lessons_per_month' => $plan['lessons_per_month'],
                ],
            ]);

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'payment_transaction',
                'subject_id' => (string) $tx->id,
                'action' => 'payment.sandbox_checkout_created',
                'purpose' => 'Sandbox checkout session created',
                'metadata' => [
                    'provider' => $tx->provider,
                    'plan_code' => $plan['code'],
                    'market_code' => $tx->market_code,
                    'amount_minor' => (int) $tx->amount_minor,
                    'currency_code' => $tx->currency_code,
                ],
            ]);

            return $tx;
        });

        return [
            'transaction_id' => (int) $tx->id,
            'payment_id' => (int) $tx->id,
            'provider' => $tx->provider,
            'status' => $tx->status,
            'plan_code' => $plan['code'],
            'market_code' => $tx->market_code,
            'amount_minor' => (int) $tx->amount_minor,
            'currency_code' => $tx->currency_code,
        ];
    }

    /** @return array<string, mixed> */
    public function showAuthorized(User $user, string $paymentId): array
    {
        if (! ctype_digit($paymentId)) {
            throw ApiException::notFound(__('payments.payment_not_found'));
        }

        $tx = PaymentTransaction::query()->whereKey((int) $paymentId)->first();
        if ($tx === null) {
            throw ApiException::notFound(__('payments.payment_not_found'));
        }

        if (! $user->isAdmin() && (int) $tx->user_id !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $meta = is_array($tx->metadata) ? $tx->metadata : [];

        return [
            'id' => (int) $tx->id,
            'payment_id' => (int) $tx->id,
            'user_id' => (int) $tx->user_id,
            'subscription_id' => $tx->subscription_id !== null ? (int) $tx->subscription_id : null,
            'plan_code' => isset($meta['plan_code']) ? (string) $meta['plan_code'] : null,
            'market_code' => $tx->market_code,
            'provider' => $tx->provider,
            'status' => $tx->status,
            'refund_status' => $tx->refund_status,
            'amount_minor' => (int) $tx->amount_minor,
            'currency_code' => $tx->currency_code,
            'created_at' => $tx->created_at?->toIso8601String(),
            'updated_at' => $tx->updated_at?->toIso8601String(),
        ];
    }
}
