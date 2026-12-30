<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

enum ReportReason: string
{
    case Harassment = 'harassment';
    case ContactSharing = 'contact_sharing';
    case InappropriateContent = 'inappropriate_content';
    case Safeguarding = 'safeguarding';
    case Spam = 'spam';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
