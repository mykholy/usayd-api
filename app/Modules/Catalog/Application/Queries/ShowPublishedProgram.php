<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Application\DTOs\ProgramDetailRead;
use App\Modules\Catalog\Application\Ports\CatalogReader;

final readonly class ShowPublishedProgram
{
    public function __construct(private CatalogReader $reader) {}

    public function execute(string $identifier): ?ProgramDetailRead
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        return $this->reader->findPublishedProgram($trimmed);
    }
}
