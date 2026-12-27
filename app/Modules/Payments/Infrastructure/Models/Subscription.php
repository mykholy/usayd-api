<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class Subscription extends Model
{
    protected $table = 'subscriptions';

    protected $fillable = ['learner_id', 'program_id', 'plan_code', 'status', 'credits_remaining', 'currency_code', 'current_period_start', 'current_period_end'];

    protected function casts(): array
    {
        return ['learner_id' => 'integer', 'program_id' => 'integer', 'credits_remaining' => 'integer', 'current_period_start' => 'datetime', 'current_period_end' => 'datetime'];
    }
}
