<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PricingPlan extends Model
{
    protected $table = 'pricing_plans';

    protected $fillable = ['market_code', 'program_id', 'code', 'name_ar', 'name_en', 'currency_code', 'unit_amount_minor', 'fraction_digits', 'lessons_per_month', 'billing_period', 'is_active'];

    protected function casts(): array
    {
        return ['program_id' => 'integer', 'unit_amount_minor' => 'integer', 'fraction_digits' => 'integer', 'lessons_per_month' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Market, $this> */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'market_code', 'code');
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}
