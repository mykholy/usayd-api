<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Persistence;

use App\Modules\Catalog\Application\DTOs\MarketRead;
use App\Modules\Catalog\Application\DTOs\PaginatedPrograms;
use App\Modules\Catalog\Application\DTOs\PricingPlanRead;
use App\Modules\Catalog\Application\DTOs\ProgramDetailRead;
use App\Modules\Catalog\Application\DTOs\ProgramSummaryRead;
use App\Modules\Catalog\Application\Ports\CatalogReader;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Database\Eloquent\Builder;

final class EloquentCatalogReader implements CatalogReader, PricingPlanQuoteReader
{
    public function activeMarkets(): array
    {
        return Market::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(fn (Market $m): MarketRead => new MarketRead($m->code, $m->name_ar, $m->name_en, $m->currency_code, $m->default_timezone, (bool) $m->waitlist_only))
            ->values()->all();
    }

    public function activePricingPlans(?string $marketCode, ?string $programSlug): array
    {
        $query = PricingPlan::query()
            ->with('program')
            ->where('is_active', true)
            ->whereHas('market', fn (Builder $mq) => $mq->where('is_active', true)->when($marketCode !== null, fn (Builder $q) => $q->where('code', $marketCode)))
            ->where(fn (Builder $pq) => $pq->whereNull('program_id')->orWhereHas('program', fn (Builder $pr) => $pr->where('is_published', true)));

        if ($programSlug !== null) {
            $query->whereHas('program', fn (Builder $pr) => $pr->where('is_published', true)->where('slug', $programSlug));
        }

        return $query->orderBy('market_code')->orderBy('unit_amount_minor')->orderBy('code')->get()
            ->map(fn (PricingPlan $p): PricingPlanRead => $this->toPlan($p, $p->program?->slug))
            ->values()->all();
    }

    public function publishedPrograms(int $page, int $perPage, ?string $level, ?string $search): PaginatedPrograms
    {
        $query = Program::query()->where('is_published', true)
            ->when($level !== null && $level !== '', fn (Builder $q) => $q->where('level', $level))
            ->when($search !== null && $search !== '', function (Builder $q) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $s) => $s->where('title_ar', 'like', $like)->orWhere('title_en', 'like', $like)->orWhere('summary_ar', 'like', $like)->orWhere('summary_en', 'like', $like)->orWhere('slug', 'like', $like));
            });

        $total = (clone $query)->count();
        $items = $query->orderBy('sort_order')->orderBy('id')->forPage($page, $perPage)->get()
            ->map(fn (Program $p): ProgramSummaryRead => new ProgramSummaryRead((int) $p->id, $p->slug, $p->title_ar, $p->title_en, $p->summary_ar, $p->summary_en, $p->level, $p->audience, (int) $p->duration_minutes))
            ->values()->all();

        return new PaginatedPrograms($items, $total, $perPage, $page, max(1, (int) ceil($total / $perPage)));
    }

    public function findPublishedProgram(string $identifier): ?ProgramDetailRead
    {
        $p = Program::query()->where('is_published', true)
            ->with(['pricingPlans' => fn ($q) => $q->where('is_active', true)->whereHas('market', fn (Builder $m) => $m->where('is_active', true))->orderBy('market_code')->orderBy('unit_amount_minor')->orderBy('code')])
            ->when(ctype_digit($identifier), fn (Builder $q) => $q->where('id', (int) $identifier), fn (Builder $q) => $q->where('slug', $identifier))
            ->first();

        if ($p === null) {
            return null;
        }

        $plans = $p->pricingPlans->map(fn (PricingPlan $pl): PricingPlanRead => $this->toPlan($pl, $p->slug))->values()->all();

        return new ProgramDetailRead((int) $p->id, $p->slug, $p->title_ar, $p->title_en, $p->summary_ar, $p->summary_en, $p->description_ar, $p->description_en, $p->level, $p->audience, (int) $p->duration_minutes, $plans);
    }

    public function findActivePlanForQuote(string $planCode, ?string $marketCode = null): ?array
    {
        $plan = PricingPlan::query()
            ->where('code', $planCode)
            ->where('is_active', true)
            ->whereHas('market', fn (Builder $m) => $m->where('is_active', true)->when($marketCode !== null, fn (Builder $q) => $q->where('code', $marketCode)))
            ->first();

        if ($plan === null) {
            return null;
        }

        return [
            'code' => $plan->code,
            'market_code' => $plan->market_code,
            'currency_code' => $plan->currency_code,
            'unit_amount_minor' => (int) $plan->unit_amount_minor,
            'fraction_digits' => (int) $plan->fraction_digits,
        ];
    }

    public function findActivePlanForCheckout(string $planCode, ?string $marketCode = null): ?array
    {
        $plan = PricingPlan::query()
            ->where('code', $planCode)
            ->where('is_active', true)
            ->whereHas('market', fn (Builder $m) => $m->where('is_active', true)->when($marketCode !== null, fn (Builder $q) => $q->where('code', $marketCode)))
            ->first();

        if ($plan === null) {
            return null;
        }

        return [
            'id' => (int) $plan->id,
            'program_id' => $plan->program_id !== null ? (int) $plan->program_id : null,
            'lessons_per_month' => (int) $plan->lessons_per_month,
            'code' => $plan->code,
            'market_code' => $plan->market_code,
            'currency_code' => $plan->currency_code,
            'unit_amount_minor' => (int) $plan->unit_amount_minor,
            'fraction_digits' => (int) $plan->fraction_digits,
        ];
    }

    private function toPlan(PricingPlan $plan, ?string $programSlug): PricingPlanRead
    {
        return new PricingPlanRead($plan->code, $plan->market_code, $programSlug, $plan->name_ar, $plan->name_en, $plan->currency_code, (int) $plan->unit_amount_minor, (int) $plan->fraction_digits, (int) $plan->lessons_per_month, $plan->billing_period);
    }
}
