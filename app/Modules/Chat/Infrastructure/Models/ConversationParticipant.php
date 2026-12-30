<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class ConversationParticipant extends Model
{
    protected $table = 'conversation_participants';

    protected $fillable = [
        'conversation_id', 'user_id', 'role',
        'last_read_seq', 'last_delivered_seq',
        'muted_until', 'pinned_at', 'hidden_before_seq',
    ];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'last_read_seq' => 'integer',
            'last_delivered_seq' => 'integer',
            'muted_until' => 'datetime',
            'pinned_at' => 'datetime',
            'hidden_before_seq' => 'integer',
        ];
    }
}
