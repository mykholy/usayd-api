<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class PaymentWebhookEvent extends Model
{
    protected $table = 'payment_webhook_events';

    protected $fillable = ['provider', 'event_id', 'payload_hash', 'status', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
