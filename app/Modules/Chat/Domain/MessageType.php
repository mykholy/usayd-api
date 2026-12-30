<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

enum MessageType: string
{
    case Text = 'text';
    case AyahRef = 'ayah_ref';
    case Recitation = 'recitation';
    case Homework = 'homework';
    case LessonSummary = 'lesson_summary';
    case System = 'system';

    public function isClientAllowed(): bool
    {
        return $this !== self::System;
    }

    public static function isUnsupportedMediaType(string $type): bool
    {
        return in_array($type, ['voice', 'image', 'video', 'file'], true);
    }
}
