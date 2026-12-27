<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Payments\Domain\QuoteBreakdown;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class SubscriptionQuoteController
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $user = $request->user();

        $query = Subscription::query()->where('learner_id', $user->id);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (Subscription $s): array => [
                'id' => (int) $s->id, 'learner_id' => (int) $s->learner_id, 'program_id' => $s->program_id,
                'plan_code' => $s->plan_code, 'status' => $s->status, 'credits_remaining' => (int) $s->credits_remaining,
                'currency_code' => $s->currency_code,
                'current_period_start' => $s->current_period_start?->toIso8601String(),
                'current_period_end' => $s->current_period_end?->toIso8601String(),
            ])->values()->all(),
            'meta' => ['total' => $total, 'per_page' => $perPage, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    public function quote(Request $request, PricingPlanQuoteReader $plans): JsonResponse
    {
        $v = $request->validate([
            'plan_code' => ['required', 'string', 'max:64'],
            'market_code' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'discount_minor' => ['nullable', 'integer', 'min:0'],
            'tax_minor' => ['nullable', 'integer', 'min:0'],
        ]);

        $plan = $plans->findActivePlanForQuote($v['plan_code'], $v['market_code'] ?? null);
        if ($plan === null) {
            throw ApiException::notFound();
        }

        try {
            $breakdown = new QuoteBreakdown($plan['unit_amount_minor'], (int) ($v['discount_minor'] ?? 0), (int) ($v['tax_minor'] ?? 0));
        } catch (InvalidArgumentException) {
            throw ApiException::validation(['discount_minor' => ['Invalid quote discount or tax amount.']]);
        }

        // Read-only quote preview: never creates a charge or mutates billing state.
        return response()->json(['data' => [
            'plan_code' => $plan['code'],
            'market_code' => $plan['market_code'],
            'currency_code' => $plan['currency_code'],
            'fraction_digits' => $plan['fraction_digits'],
            'subtotal_minor' => $breakdown->original,
            'discount_minor' => $breakdown->discount,
            'tax_minor' => $breakdown->tax,
            'total_minor' => $breakdown->total,
            'checkout_enabled' => false,
            'expires_at' => now()->utc()->addMinutes(15)->toIso8601String(),
        ]]);
    }
}
