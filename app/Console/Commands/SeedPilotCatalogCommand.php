<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\PilotCatalogSeeder;
use Illuminate\Console\Command;

final class SeedPilotCatalogCommand extends Command
{
    protected $signature = 'usayd:seed-pilot-catalog';

    protected $description = 'Idempotently seed the Egypt pilot market, published adult programs, and quote pricing plans without modifying existing rows.';

    public function handle(PilotCatalogSeeder $seeder): int
    {
        $seeder->run();

        $this->info('Pilot catalog ensured idempotently (EG market, 3 programs, 3 pricing plans).');

        return self::SUCCESS;
    }
}
