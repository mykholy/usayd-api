<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class Booking extends Model
{
    protected $table = 'bookings';

    protected $fillable = ['learner_id', 'teacher_id', 'slot_id', 'program_id', 'subscription_id', 'starts_at', 'ends_at', 'status', 'meeting_url'];

    protected function casts(): array
    {
        return ['learner_id' => 'integer', 'teacher_id' => 'integer', 'slot_id' => 'integer', 'program_id' => 'integer', 'subscription_id' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
