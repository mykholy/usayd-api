<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class Market extends Model
{
    protected $table = 'markets';

    protected $fillable = ['code', 'name_ar', 'name_en', 'currency_code', 'is_active', 'default_timezone', 'waitlist_only'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'waitlist_only' => 'boolean'];
    }
}
