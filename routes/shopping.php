<?php

use App\Shopping\Http\Controllers\ShoppingCatalogController;
use App\Shopping\Http\Controllers\ShoppingInsightsController;
use App\Shopping\Http\Controllers\ShoppingListController;
use App\Shopping\Http\Controllers\ShoppingModuleController;
use App\Shopping\Http\Controllers\ShoppingReceiptController;
use App\Shopping\Http\Controllers\ShoppingStoreController;
use App\Shopping\Http\Controllers\ShoppingSuggestionController;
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

    Route::get('shopping/receipts', [ShoppingReceiptController::class, 'index'])->name('shopping.receipts.index');
    Route::post('shopping/receipts', [ShoppingReceiptController::class, 'store'])->name('shopping.receipts.store');
    Route::get('shopping/receipts/{receipt}', [ShoppingReceiptController::class, 'show'])->name('shopping.receipts.show');
    Route::get('shopping/receipts/{receipt}/files/{file}', [ShoppingReceiptController::class, 'file'])->name('shopping.receipts.files.show');
    Route::get('shopping/receipts/{receipt}/files/{file}/thumbnail', [ShoppingReceiptController::class, 'thumbnail'])->name('shopping.receipts.files.thumbnail');
    Route::post('shopping/receipts/{receipt}/confirm', [ShoppingReceiptController::class, 'confirm'])->name('shopping.receipts.confirm');
    Route::post('shopping/receipts/{receipt}/retry', [ShoppingReceiptController::class, 'retry'])->name('shopping.receipts.retry');
    Route::delete('shopping/receipts/{receipt}', [ShoppingReceiptController::class, 'destroy'])->name('shopping.receipts.destroy');

    Route::get('shopping/insights', [ShoppingInsightsController::class, 'index'])->name('shopping.insights.index');
    Route::get('shopping/insights/items/{item}', [ShoppingInsightsController::class, 'itemHistory'])->name('shopping.insights.items.show');

    Route::post('shopping/suggestions/{item}/accept', [ShoppingSuggestionController::class, 'accept'])->name('shopping.suggestions.accept');
    Route::post('shopping/suggestions/accept-bulk', [ShoppingSuggestionController::class, 'acceptBulk'])->name('shopping.suggestions.accept-bulk');
    Route::post('shopping/suggestions/{item}/snooze', [ShoppingSuggestionController::class, 'snooze'])->name('shopping.suggestions.snooze');
    Route::post('shopping/suggestions/plan-trips', [ShoppingSuggestionController::class, 'planTrips'])->name('shopping.suggestions.plan-trips');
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
