<?php

declare(strict_types=1);

use App\Modules\Catalog\Http\Controllers\V1\ProgramController;
use App\Modules\Catalog\Http\Controllers\V1\PublicCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('/public/markets', [PublicCatalogController::class, 'markets'])->name('api.v1.public.markets');
Route::get('/public/pricing', [PublicCatalogController::class, 'pricing'])->name('api.v1.public.pricing');
Route::get('/programs', [ProgramController::class, 'index'])->name('api.v1.programs.index');
Route::get('/programs/{programId}', [ProgramController::class, 'show'])->name('api.v1.programs.show');
