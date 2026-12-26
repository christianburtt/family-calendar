<?php

use App\Shopping\Http\Controllers\ShoppingCatalogController;
use App\Shopping\Http\Controllers\ShoppingListController;
use App\Shopping\Http\Controllers\ShoppingModuleController;
use App\Shopping\Http\Controllers\ShoppingStoreController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Shopping routes
|--------------------------------------------------------------------------
|
| Everything here sits behind the household's module switch and the viewer's
| membership of it. The guard resolves the calendar once and hangs it on the
| request, so no controller has to decide which household it is serving.
|
*/

Route::middleware(['auth', 'verified', 'shopping.enabled'])->group(function (): void {
    Route::get('shopping', [ShoppingListController::class, 'index'])->name('shopping.index');
    Route::post('shopping/entries', [ShoppingListController::class, 'store'])->name('shopping.entries.store');
    Route::patch('shopping/entries/{entry}', [ShoppingListController::class, 'update'])->name('shopping.entries.update');
    Route::post('shopping/entries/{entry}/toggle', [ShoppingListController::class, 'toggle'])->name('shopping.entries.toggle');
    Route::delete('shopping/entries/{entry}', [ShoppingListController::class, 'destroy'])->name('shopping.entries.destroy');
    Route::delete('shopping/entries-checked', [ShoppingListController::class, 'clearChecked'])->name('shopping.entries.clear-checked');

    Route::get('shopping/catalog', [ShoppingCatalogController::class, 'index'])->name('shopping.catalog.index');
    Route::post('shopping/catalog', [ShoppingCatalogController::class, 'store'])->name('shopping.catalog.store');
    Route::patch('shopping/catalog/{item}', [ShoppingCatalogController::class, 'update'])->name('shopping.catalog.update');
    Route::delete('shopping/catalog/{item}', [ShoppingCatalogController::class, 'destroy'])->name('shopping.catalog.destroy');

    Route::get('shopping/stores', [ShoppingStoreController::class, 'index'])->name('shopping.stores.index');
    Route::post('shopping/stores', [ShoppingStoreController::class, 'store'])->name('shopping.stores.store');
    Route::patch('shopping/stores/{store}', [ShoppingStoreController::class, 'update'])->name('shopping.stores.update');
    Route::delete('shopping/stores/{store}', [ShoppingStoreController::class, 'destroy'])->name('shopping.stores.destroy');
});

/*
 * Switching the module on has to work while it is still off, so this route
 * sits outside the gate it controls. Authorisation is the calendar's owner,
 * not membership of an already-enabled household.
 */
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::patch('calendars/{calendar}/modules/shopping', [ShoppingModuleController::class, 'update'])
        ->name('calendars.modules.shopping.update');
});
