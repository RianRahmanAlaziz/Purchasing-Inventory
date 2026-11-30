<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ItemImportController;
use Illuminate\Support\Facades\Route;

Route::post('/items/import', [ItemImportController::class, 'store'])->name('items.import');
Route::post('/items/import/preview', [ItemImportController::class, 'preview'])->name('items.import.preview');
Route::get('/items/import/template', [ItemImportController::class, 'template'])->name('items.import.template');
