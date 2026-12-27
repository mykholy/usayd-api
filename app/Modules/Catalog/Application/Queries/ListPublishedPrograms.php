<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Application\DTOs\PaginatedPrograms;
use App\Modules\Catalog\Application\Ports\CatalogReader;
use InvalidArgumentException;

final readonly class ListPublishedPrograms
{
    public const MAX_PER_PAGE = 50;

    public const DEFAULT_PER_PAGE = 20;

    public function __construct(private CatalogReader $reader) {}

    public function execute(int $page, int $perPage, ?string $level, ?string $search): PaginatedPrograms
    {
        if ($page < 1 || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new InvalidArgumentException('invalid_pagination');
        }

        return $this->reader->publishedPrograms($page, $perPage, $level, $search);
    }
}
