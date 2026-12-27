<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class AvailabilitySlot extends Model
{
    protected $table = 'availability_slots';

    protected $fillable = ['teacher_id', 'program_id', 'starts_at', 'ends_at', 'status'];

    protected function casts(): array
    {
        return ['teacher_id' => 'integer', 'program_id' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
