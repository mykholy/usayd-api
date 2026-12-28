<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class LessonSessionEvent extends Model
{
    protected $table = 'lesson_session_events';

    protected $fillable = [
        'booking_id',
        'user_id',
        'role',
        'event_type',
        'provider',
        'occurred_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'user_id' => 'integer',
            'occurred_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
