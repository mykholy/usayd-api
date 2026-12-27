<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\PaymentWebhookEvent;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Services\Outbox\TransactionalOutboxService;
use App\Support\Database\ResilientTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CheckoutWebhookController
{
    public function checkout(Request $request, PricingPlanQuoteReader $plans): JsonResponse
    {
        if (! config('payments.sandbox_enabled', false)) {
            throw ApiException::forbidden('payments_sandbox_disabled');
        }

        $v = $request->validate([
            'plan_code' => ['required', 'string', 'max:64'],
            'market_code' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'provider' => ['nullable', 'string', 'in:sandbox'],
        ]);

        $plan = $plans->findActivePlanForCheckout($v['plan_code'], $v['market_code'] ?? null);
        if ($plan === null) {
            throw ApiException::notFound();
        }

        $user = $request->user();
        $tx = ResilientTransaction::run(function () use ($user, $plan, $v, $request): PaymentTransaction {
            $tx = PaymentTransaction::query()->create([
                'user_id' => $user->id,
                'pricing_plan_id' => $plan['id'],
                'market_code' => $plan['market_code'],
                'provider' => $v['provider'] ?? 'sandbox',
                'status' => 'pending',
                'amount_minor' => $plan['unit_amount_minor'],
                'currency_code' => $plan['currency_code'],
                'idempotency_key' => $request->header('Idempotency-Key'),
                'metadata' => ['plan_code' => $plan['code'], 'program_id' => $plan['program_id'], 'lessons_per_month' => $plan['lessons_per_month']],
            ]);

            AuditEvent::query()->create([
                'actor_id' => $user->id, 'subject_type' => 'payment_transaction', 'subject_id' => (string) $tx->id,
                'action' => 'payment.sandbox_checkout_created', 'purpose' => 'Sandbox checkout session created',
                'metadata' => ['provider' => $tx->provider, 'amount_minor' => $tx->amount_minor, 'currency_code' => $tx->currency_code],
            ]);

            return $tx;
        });

        return response()->json(['data' => [
            'transaction_id' => (int) $tx->id, 'provider' => $tx->provider, 'status' => $tx->status,
            'plan_code' => $plan['code'], 'market_code' => $tx->market_code,
            'amount_minor' => (int) $tx->amount_minor, 'currency_code' => $tx->currency_code,
        ]], 201);
    }

    public function webhook(Request $request, string $provider, TransactionalOutboxService $outbox): JsonResponse
    {
        if (! preg_match('/^[a-z0-9_-]{2,32}$/', $provider)) {
            throw ApiException::notFound();
        }

        $secret = (string) config('payments.webhook_secret', '');
        $signature = (string) $request->header('X-Usayd-Webhook-Signature', '');
        if ($secret === '' || $signature === '') {
            throw ApiException::unauthorized('invalid_webhook_signature');
        }

        $raw = $request->getContent();
        $expected = hash_hmac('sha256', $raw, $secret);
        if (! hash_equals($expected, strtolower(trim($signature)))) {
            throw ApiException::unauthorized('invalid_webhook_signature');
        }

        $v = $request->validate([
            'event_id' => ['required', 'string', 'max:128'],
            'type' => ['required', 'string', 'in:payment.succeeded,payment.failed,payment.refunded'],
            'transaction_id' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $result = ResilientTransaction::run(function () use ($provider, $v, $raw, $outbox): array {
                PaymentWebhookEvent::query()->create([
                    'provider' => $provider, 'event_id' => $v['event_id'],
                    'payload_hash' => hash('sha256', $raw), 'status' => 'processed', 'processed_at' => now()->utc(),
                ]);

                $tx = PaymentTransaction::query()->whereKey((int) $v['transaction_id'])->lockForUpdate()->first();
                if ($tx === null) {
                    throw ApiException::notFound();
                }

                $subId = $tx->subscription_id;
                if ($v['type'] === 'payment.succeeded') {
                    if ($tx->status === 'succeeded' && $tx->subscription_id !== null) {
                        return ['duplicate' => true, 'status' => $tx->status, 'subscription_id' => (int) $tx->subscription_id];
                    }
                    $meta = is_array($tx->metadata) ? $tx->metadata : [];
                    $now = now()->utc();
                    $sub = Subscription::query()->create([
                        'learner_id' => $tx->user_id, 'program_id' => $meta['program_id'] ?? null,
                        'plan_code' => (string) ($meta['plan_code'] ?? 'sandbox'), 'status' => SubscriptionState::Active->value,
                        'credits_remaining' => (int) ($meta['lessons_per_month'] ?? 4), 'currency_code' => $tx->currency_code,
                        'current_period_start' => $now, 'current_period_end' => $now->copy()->addMonth(),
                    ]);
                    $subId = (int) $sub->id;
                    $tx->update(['status' => 'succeeded', 'subscription_id' => $subId]);
                    $outbox->record('subscription.activated', 'subscription', (string) $subId, [
                        'learner_id' => $tx->user_id, 'transaction_id' => $tx->id, 'provider' => $provider,
                    ], ['idempotency_key' => "sub-active-{$provider}-{$v['event_id']}"]);
                } elseif ($v['type'] === 'payment.failed') {
                    $tx->update(['status' => 'failed']);
                } else {
                    $tx->update(['refund_status' => 'refunded']);
                }

                AuditEvent::query()->create([
                    'actor_id' => $tx->user_id, 'subject_type' => 'payment_transaction', 'subject_id' => (string) $tx->id,
                    'action' => "webhook.{$v['type']}", 'purpose' => 'Signed payment webhook processed',
                    'metadata' => ['provider' => $provider, 'event_id' => $v['event_id'], 'subscription_id' => $subId],
                ]);

                return ['duplicate' => false, 'status' => $tx->status, 'subscription_id' => $subId];
            });
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                return response()->json(['data' => ['duplicate' => true, 'event_id' => $v['event_id']]]);
            }
            throw $e;
        }

        return response()->json(['data' => $result]);
    }

    public function renew(Request $request, string $subscriptionId): JsonResponse
    {
        return $this->mutateSubscription($request, $subscriptionId, 'renew');
    }

    public function cancel(Request $request, string $subscriptionId): JsonResponse
    {
        return $this->mutateSubscription($request, $subscriptionId, 'cancel');
    }

    public function refundRequest(Request $request, string $subscriptionId): JsonResponse
    {
        return $this->mutateSubscription($request, $subscriptionId, 'refund_request');
    }

    private function mutateSubscription(Request $request, string $subscriptionId, string $op): JsonResponse
    {
        if (! ctype_digit($subscriptionId)) {
            throw ApiException::notFound();
        }
        $user = $request->user();
        $reason = $request->input('reason');

        $payload = ResilientTransaction::run(function () use ($subscriptionId, $user, $op, $reason): array {
            $sub = Subscription::query()->whereKey((int) $subscriptionId)->lockForUpdate()->first();
            if ($sub === null) {
                throw ApiException::notFound();
            }
            if (! $user->isAdmin() && (int) $sub->learner_id !== (int) $user->id) {
                throw ApiException::forbidden();
            }

            if ($op === 'renew') {
                $base = $sub->current_period_end && $sub->current_period_end->isFuture() ? $sub->current_period_end : now()->utc();
                $sub->update(['status' => SubscriptionState::Active->value, 'current_period_end' => $base->copy()->addMonth(), 'credits_remaining' => (int) $sub->credits_remaining + 4]);
            } elseif ($op === 'cancel') {
                if ($sub->status === SubscriptionState::Cancelled->value) {
                    throw ApiException::conflict('subscription_already_cancelled');
                }
                $sub->update(['status' => SubscriptionState::Cancelled->value]);
            } else {
                PaymentTransaction::query()->where('subscription_id', $sub->id)->latest('id')->first()?->update(['refund_status' => 'requested']);
            }

            AuditEvent::query()->create([
                'actor_id' => $user->id, 'subject_type' => 'subscription', 'subject_id' => (string) $sub->id,
                'action' => "subscription.{$op}", 'purpose' => "Subscription {$op} via API",
                'metadata' => ['reason' => is_string($reason) ? mb_substr($reason, 0, 500) : null],
            ]);

            return [
                'id' => (int) $sub->id, 'status' => $sub->status, 'credits_remaining' => (int) $sub->credits_remaining,
                'current_period_end' => $sub->current_period_end?->toIso8601String(),
                'refund_requested' => $op === 'refund_request',
            ];
        });

        return response()->json(['data' => $payload]);
    }
}
