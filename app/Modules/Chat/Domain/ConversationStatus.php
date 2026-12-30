<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

enum ConversationStatus: string
{
    case Active = 'active';
    case ReadOnly = 'read_only';
    case Archived = 'archived';

    public function allowsSending(): bool
    {
        return $this === self::Active;
    }
}
