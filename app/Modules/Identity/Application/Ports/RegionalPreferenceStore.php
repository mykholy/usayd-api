<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Ports;

interface RegionalPreferenceStore
{
    /**
     * @return array{locale: string, country_selected: string, timezone_id: string}
     */
    public function update(int $accountId, ?string $locale, ?string $timezone): array;
}
