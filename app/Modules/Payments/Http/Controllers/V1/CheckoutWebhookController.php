<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Http\Requests\CreateCheckoutRequest;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Modules\Payments\Infrastructure\Services\PaymentCheckoutService;
use App\Modules\Payments\Infrastructure\Services\PaymentWebhookService;
use App\Support\Database\ResilientTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CheckoutWebhookController
{
    public function checkout(CreateCheckoutRequest $request, PaymentCheckoutService $checkouts): JsonResponse
    {
        $v = $request->validated();
        $data = $checkouts->createSandboxCheckout(
            user: $request->user(),
            planCode: $v['plan_code'],
            marketCode: $v['market_code'] ?? null,
            provider: $v['provider'] ?? 'sandbox',
            idempotencyKey: $request->header('Idempotency-Key'),
        );

        return response()->json(['data' => $data], 201);
    }

    public function showPayment(Request $request, string $paymentId, PaymentCheckoutService $checkouts): JsonResponse
    {
        return response()->json(['data' => $checkouts->showAuthorized($request->user(), $paymentId)]);
    }

    public function webhook(Request $request, string $provider, PaymentWebhookService $webhooks): JsonResponse
    {
        $result = $webhooks->handle(
            provider: $provider,
            rawBody: $request->getContent(),
            signatureHeader: (string) $request->header('X-Usayd-Webhook-Signature', ''),
            timestampHeader: $request->header('X-Usayd-Webhook-Timestamp'),
        );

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
