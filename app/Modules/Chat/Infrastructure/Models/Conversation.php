<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class Conversation extends Model
{
    protected $table = 'conversations';

    protected $fillable = ['assignment_id', 'learner_id', 'teacher_id', 'status', 'last_seq'];

    protected function casts(): array
    {
        return [
            'assignment_id' => 'integer',
            'learner_id' => 'integer',
            'teacher_id' => 'integer',
            'last_seq' => 'integer',
        ];
    }
}
