<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Modules\Catalog\Application\DTOs\ProgramSummaryRead;
use App\Modules\Catalog\Application\Queries\ListPublishedPrograms;
use App\Modules\Catalog\Application\Queries\ShowPublishedProgram;
use App\Modules\Catalog\Http\Requests\ListProgramsRequest;
use App\Modules\Catalog\Http\Requests\LocaleQueryRequest;
use App\Modules\Catalog\Http\Resources\CatalogResource;
use Illuminate\Http\JsonResponse;

final class ProgramController
{
    public function index(ListProgramsRequest $request, ListPublishedPrograms $query): JsonResponse
    {
        $locale = $request->resolvedLocale();
        $page = $query->execute(
            $request->pageNumber(),
            $request->perPageCount(),
            $request->levelFilter(),
            $request->searchTerm(),
        );

        return response()
            ->json([
                'data' => array_map(
                    fn (ProgramSummaryRead $program): array => CatalogResource::programSummary($program, $locale),
                    $page->items,
                ),
                'meta' => [
                    'locale' => $locale,
                    'total' => $page->total,
                    'per_page' => $page->perPage,
                    'current_page' => $page->currentPage,
                    'last_page' => $page->lastPage,
                ],
            ])
            ->header('Content-Language', $locale);
    }

    public function show(LocaleQueryRequest $request, string $programId, ShowPublishedProgram $query): JsonResponse
    {
        $locale = $request->resolvedLocale();
        $program = $query->execute($programId);

        if ($program === null) {
            throw ApiException::notFound();
        }

        return response()
            ->json([
                'data' => CatalogResource::programDetail($program, $locale),
            ])
            ->header('Content-Language', $locale);
    }
}
