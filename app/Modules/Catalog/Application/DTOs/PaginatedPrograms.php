<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\DTOs;

final readonly class PaginatedPrograms
{
    /**
     * @param  list<ProgramSummaryRead>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $perPage,
        public int $currentPage,
        public int $lastPage,
    ) {}
}
