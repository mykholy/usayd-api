<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class PaymentTransaction extends Model
{
    protected $table = 'payment_transactions';

    protected $fillable = [
        'user_id', 'subscription_id', 'pricing_plan_id', 'market_code',
        'provider', 'status', 'amount_minor', 'currency_code',
        'idempotency_key', 'refund_status', 'metadata',
    ];

    protected $hidden = [
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'subscription_id' => 'integer',
            'pricing_plan_id' => 'integer',
            'amount_minor' => 'integer',
            'metadata' => 'array',
        ];
    }
}
