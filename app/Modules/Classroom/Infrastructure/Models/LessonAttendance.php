<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class LessonAttendance extends Model
{
    protected $table = 'lesson_attendances';

    protected $fillable = [
        'booking_id',
        'teacher_id',
        'learner_id',
        'status',
        'notes',
        'marked_by',
        'marked_at',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'teacher_id' => 'integer',
            'learner_id' => 'integer',
            'marked_by' => 'integer',
            'marked_at' => 'datetime',
        ];
    }
}
