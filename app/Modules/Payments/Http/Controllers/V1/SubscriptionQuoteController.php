<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Modules\Payments\Application\Services\CheckoutQuoteCalculator;
use App\Modules\Payments\Http\Requests\CreateCheckoutQuoteRequest;
use App\Modules\Payments\Http\Requests\ListSubscriptionsRequest;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use DomainException;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

final class SubscriptionQuoteController
{
    public function index(ListSubscriptionsRequest $request): JsonResponse
    {
        $v = $request->validated();
        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $user = $request->user();

        $query = Subscription::query()->where('learner_id', $user->id);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (Subscription $s): array => [
                'id' => (int) $s->id,
                'learner_id' => (int) $s->learner_id,
                'program_id' => $s->program_id,
                'plan_code' => $s->plan_code,
                'status' => $s->status,
                'credits_remaining' => (int) $s->credits_remaining,
                'currency_code' => $s->currency_code,
                'current_period_start' => $s->current_period_start?->toIso8601String(),
                'current_period_end' => $s->current_period_end?->toIso8601String(),
            ])->values()->all(),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function quote(CreateCheckoutQuoteRequest $request, CheckoutQuoteCalculator $calculator): JsonResponse
    {
        $v = $request->validated();

        try {
            $result = $calculator->calculate($v['plan_code'], $v['market_code'] ?? null);
        } catch (DomainException) {
            throw ApiException::notFound(__('payments.payment_plan_unavailable'));
        } catch (InvalidArgumentException) {
            throw ApiException::validation(['plan_code' => [__('payments.invalid_quote_amounts')]]);
        }

        return response()->json(['data' => $result->toArray()]);
    }
}
