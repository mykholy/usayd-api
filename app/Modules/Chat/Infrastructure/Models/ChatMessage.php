<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class ChatMessage extends Model
{
    protected $table = 'chat_messages';

    protected $fillable = [
        'conversation_id', 'sender_id', 'client_id', 'source_event_id',
        'seq', 'type', 'body', 'payload', 'reply_to_id',
        'version', 'edited_at', 'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'sender_id' => 'integer',
            'seq' => 'integer',
            'payload' => 'array',
            'reply_to_id' => 'integer',
            'version' => 'integer',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
