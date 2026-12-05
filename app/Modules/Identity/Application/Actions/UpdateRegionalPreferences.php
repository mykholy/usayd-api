<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Actions;

use App\Modules\Identity\Application\Ports\IdentityTransaction;
use App\Modules\Identity\Application\Ports\RegionalPreferenceStore;

final readonly class UpdateRegionalPreferences
{
    public function __construct(
        private RegionalPreferenceStore $preferences,
        private IdentityTransaction $transaction,
    ) {}

    /**
     * @return array{locale: string, country_selected: string, timezone_id: string}
     */
    public function execute(int $accountId, ?string $locale, ?string $timezone): array
    {
        return $this->transaction->run(fn () => $this->preferences->update($accountId, $locale, $timezone));
    }
}
