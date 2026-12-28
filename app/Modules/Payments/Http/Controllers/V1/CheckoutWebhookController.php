<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Modules\Payments\Http\Requests\CreateCheckoutRequest;
use App\Modules\Payments\Http\Requests\MutateSubscriptionRequest;
use App\Modules\Payments\Infrastructure\Services\PaymentCheckoutService;
use App\Modules\Payments\Infrastructure\Services\PaymentWebhookService;
use App\Modules\Payments\Infrastructure\Services\SubscriptionLifecycleService;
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

    public function renew(MutateSubscriptionRequest $request, string $subscriptionId, SubscriptionLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => $lifecycle->renew($request->user(), $subscriptionId, $request->validated('reason'))]);
    }

    public function cancel(MutateSubscriptionRequest $request, string $subscriptionId, SubscriptionLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => $lifecycle->cancel($request->user(), $subscriptionId, $request->validated('reason'))]);
    }

    public function refundRequest(MutateSubscriptionRequest $request, string $subscriptionId, SubscriptionLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => $lifecycle->refundRequest($request->user(), $subscriptionId, $request->validated('reason'))]);
    }
}
