<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class LessonReport extends Model
{
    protected $table = 'lesson_reports';

    protected $fillable = [
        'booking_id',
        'teacher_id',
        'learner_id',
        'status',
        'summary',
        'strengths',
        'next_steps',
        'homework',
        'attendance_status',
        'evaluation_json',
        'revision',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'teacher_id' => 'integer',
            'learner_id' => 'integer',
            'evaluation_json' => 'array',
            'revision' => 'integer',
            'published_at' => 'datetime',
        ];
    }
}
