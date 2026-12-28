<?php

namespace App\Shopping\Http\Controllers;

use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Http\Requests\StoreCatalogItemRequest;
use App\Shopping\Http\Requests\UpdateCatalogItemRequest;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use App\Shopping\Services\ReplenishmentCadenceService;
use App\Shopping\Services\ShoppingInsightsService;
use App\Support\TextFolding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages the household's canonical shopping item catalog.
 */
class ShoppingCatalogController extends ShoppingController
{
    /**
     * List the household's catalog items with optional search and filters.
     */
    public function index(Request $request, ShoppingInsightsService $insights, ReplenishmentCadenceService $cadence): Response
    {
        $calendar = $this->calendar($request);

        $search = TextFolding::fold($request->string('q')->toString());
        $storeId = $request->integer('store') ?: null;
        $category = $request->string('category')->toString() ?: null;
        $priceSummaries = $insights->catalogPriceSummaries($calendar);
        $cadences = $cadence->cadenceForCatalog($calendar);

        $items = ShoppingItem::query()
            ->inCalendar($calendar)
            ->with('preferredStore:id,name,color')
            ->when($search !== '', fn ($query) => $query->where('search_text', 'like', '%'.$search.'%'))
            ->when($storeId !== null, fn ($query) => $query->where('preferred_store_id', $storeId))
            ->when($category !== null, fn ($query) => $query->where('category', $category))
            ->orderBy('name')
            ->get()
            ->map(fn (ShoppingItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'category' => $item->category->value,
                'category_label' => $item->category->label(),
                'preferred_store_id' => $item->preferred_store_id,
                'preferred_store' => $item->preferredStore ? [
                    'id' => $item->preferredStore->id,
                    'name' => $item->preferredStore->name,
                    'color' => $item->preferredStore->color,
                ] : null,
                'default_quantity' => $item->default_quantity !== null ? (float) $item->default_quantity : null,
                'default_unit' => $item->default_unit,
                'restock_interval_days' => $item->restock_interval_days,
                'notes' => $item->notes,
                'price_summary' => $priceSummaries[$item->id] ?? null,
                'cadence_summary' => isset($cadences[$item->id]) ? $cadences[$item->id]->toArray() : null,
            ]);

        $stores = Store::query()
            ->inCalendar($calendar)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'color' => $store->color,
            ]);

        return Inertia::render('shopping/Catalog', [
            'items' => $items,
            'stores' => $stores,
            'categories' => array_map(
                fn (ShoppingCategory $cat): array => ['value' => $cat->value, 'label' => $cat->label()],
                ShoppingCategory::cases(),
            ),
            'filters' => [
                'q' => $request->string('q')->toString(),
                'store' => $storeId,
                'category' => $category,
            ],
        ]);
    }

    /**
     * Add a new item to the catalog.
     */
    public function store(StoreCatalogItemRequest $request): RedirectResponse
    {
        $calendar = $this->calendar($request);

        ShoppingItem::create([
            ...$request->validated(),
            'calendar_id' => $calendar->id,
            'created_by_id' => $request->user()->id,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Item added to catalog.'),
        ]);

        return back();
    }

    /**
     * Update an existing catalog item.
     */
    public function update(UpdateCatalogItemRequest $request, ShoppingItem $item): RedirectResponse
    {
        $this->ensureInCalendar($request, $item);
        Gate::authorize('update', $item);

        $item->update($request->validated());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Catalog item updated.'),
        ]);

        return back();
    }

    /**
     * Remove an item from the catalog.
     */
    public function destroy(Request $request, ShoppingItem $item): RedirectResponse
    {
        $this->ensureInCalendar($request, $item);
        Gate::authorize('delete', $item);

        $item->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Catalog item deleted.'),
        ]);

        return back();
    }
}
