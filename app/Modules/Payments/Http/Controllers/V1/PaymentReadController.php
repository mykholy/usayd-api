<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Modules\Payments\Http\Requests\ListPaymentsRequest;
use App\Modules\Payments\Infrastructure\Services\PaymentReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentReadController
{
    public function index(ListPaymentsRequest $request, PaymentReadService $reads): JsonResponse
    {
        return response()->json($reads->listOwn($request->user(), $request->validated()));
    }

    public function receipt(Request $request, string $paymentId, PaymentReadService $reads): JsonResponse
    {
        return response()->json(['data' => $reads->receipt($request->user(), $paymentId)]);
    }

    public function creditHistory(Request $request, string $subscriptionId, PaymentReadService $reads): JsonResponse
    {
        return response()->json(['data' => $reads->creditHistory($request->user(), $subscriptionId)]);
    }
}
