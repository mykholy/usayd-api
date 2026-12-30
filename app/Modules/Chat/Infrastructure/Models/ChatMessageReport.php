<?php

declare(strict_types=1);

namespace App\Modules\Chat\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class ChatMessageReport extends Model
{
    protected $table = 'chat_message_reports';

    protected $fillable = [
        'message_id', 'conversation_id', 'reporter_id',
        'reason', 'detail', 'status', 'case_id',
    ];

    protected function casts(): array
    {
        return [
            'message_id' => 'integer',
            'conversation_id' => 'integer',
            'reporter_id' => 'integer',
        ];
    }
}
