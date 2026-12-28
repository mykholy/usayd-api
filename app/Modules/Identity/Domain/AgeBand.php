<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

enum AgeBand: string
{
    case MINOR_UNDER_13 = 'minor_under_13';
    case MINOR_13_17 = 'minor_13_17';
    case ADULT = 'adult';

    public function isMinor(): bool
    {
        return $this !== self::ADULT;
    }
}
