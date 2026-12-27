<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Program extends Model
{
    protected $table = 'programs';

    protected $fillable = ['slug', 'title_ar', 'title_en', 'summary_ar', 'summary_en', 'description_ar', 'description_en', 'level', 'audience', 'duration_minutes', 'is_published', 'sort_order'];

    protected function casts(): array
    {
        return ['duration_minutes' => 'integer', 'is_published' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return HasMany<PricingPlan, $this> */
    public function pricingPlans(): HasMany
    {
        return $this->hasMany(PricingPlan::class, 'program_id');
    }
}
