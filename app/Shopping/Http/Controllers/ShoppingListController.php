<?php

namespace App\Shopping\Http\Controllers;

use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Http\Requests\StoreListEntryRequest;
use App\Shopping\Http\Requests\UpdateListEntryRequest;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Services\CadenceSuggestion;
use App\Shopping\Services\ReplenishmentCadenceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages the household's active shopping list.
 */
class ShoppingListController extends ShoppingController
{
    /**
     * Show the active and recently checked shopping list entries.
     */
    public function index(Request $request, ReplenishmentCadenceService $cadence): Response
    {
        $calendar = $this->calendar($request);

        $entries = ShoppingListEntry::query()
            ->inCalendar($calendar)
            ->with(['store:id,name,color', 'addedBy:id,name', 'checkedBy:id,name'])
            ->orderBy('is_checked')
            ->orderByDesc('checked_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ShoppingListEntry $entry): array => [
                'id' => $entry->id,
                'shopping_item_id' => $entry->shopping_item_id,
                'store_id' => $entry->store_id,
                'store' => $entry->store ? [
                    'id' => $entry->store->id,
                    'name' => $entry->store->name,
                    'color' => $entry->store->color,
                ] : null,
                'name' => $entry->name,
                'category' => $entry->category->value,
                'category_label' => $entry->category->label(),
                'quantity' => (float) $entry->quantity,
                'unit' => $entry->unit,
                'notes' => $entry->notes,
                'is_checked' => $entry->is_checked,
                'checked_at' => $entry->checked_at?->toIso8601String(),
                'added_by' => $entry->addedBy?->name,
                'checked_by' => $entry->checkedBy?->name,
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
                'sort_order' => $store->sort_order,
            ]);

        $catalogItems = ShoppingItem::query()
            ->inCalendar($calendar)
            ->orderBy('name')
            ->get()
            ->map(fn (ShoppingItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'search_text' => $item->search_text,
                'category' => $item->category->value,
                'preferred_store_id' => $item->preferred_store_id,
                'default_quantity' => $item->default_quantity !== null ? (float) $item->default_quantity : 1.0,
                'default_unit' => $item->default_unit,
            ]);

        return Inertia::render('shopping/Index', [
            'calendarId' => $calendar->id,
            'entries' => $entries,
            'stores' => $stores,
            'catalogItems' => $catalogItems,
            'suggestions' => array_map(
                fn (CadenceSuggestion $suggestion): array => $suggestion->toArray(),
                $cadence->dueSuggestions($calendar),
            ),
            'categories' => array_map(
                fn (ShoppingCategory $cat): array => ['value' => $cat->value, 'label' => $cat->label()],
                ShoppingCategory::cases(),
            ),
        ]);
    }

    /**
     * Add a catalog item or ad-hoc entry to the shopping list.
     */
    public function store(StoreListEntryRequest $request): RedirectResponse
    {
        $calendar = $this->calendar($request);
        $validated = $request->validated();

        if (isset($validated['calendar_id']) && (int) $validated['calendar_id'] !== $calendar->id) {
            abort(404);
        }

        $catalogItem = isset($validated['shopping_item_id'])
            ? ShoppingItem::query()->inCalendar($calendar)->findOrFail((int) $validated['shopping_item_id'])
            : null;

        $name = $validated['name'] ?? $catalogItem?->name;
        $category = $validated['category'] ?? $catalogItem?->category->value ?? ShoppingCategory::Other->value;
        $storeId = array_key_exists('store_id', $validated)
            ? $validated['store_id']
            : $catalogItem?->preferred_store_id;
        $quantity = $validated['quantity'] ?? ($catalogItem !== null ? $catalogItem->default_quantity : null) ?? 1;
        $unit = array_key_exists('unit', $validated)
            ? $validated['unit']
            : $catalogItem?->default_unit;

        if ($catalogItem === null && ($validated['save_to_catalog'] ?? false)) {
            $catalogItem = ShoppingItem::create([
                'calendar_id' => $calendar->id,
                'preferred_store_id' => $storeId,
                'name' => $name,
                'category' => $category,
                'default_quantity' => $quantity,
                'default_unit' => $unit,
                'created_by_id' => $request->user()->id,
            ]);
        }

        $createEntry = static function () use ($calendar, $catalogItem, $storeId, $name, $category, $quantity, $unit, $validated, $request): void {
            ShoppingListEntry::create([
                'calendar_id' => $calendar->id,
                'shopping_item_id' => $catalogItem?->id,
                'store_id' => $storeId,
                'name' => $name,
                'category' => $category,
                'quantity' => $quantity,
                'unit' => $unit,
                'notes' => $validated['notes'] ?? null,
                'is_checked' => false,
                'added_by_id' => $request->user()->id,
            ]);
        };

        if ($catalogItem !== null) {
            Cache::lock('shopping:calendar:'.$calendar->id.':list', 10)
                ->block(5, static function () use ($calendar, $catalogItem, $createEntry): void {
                    DB::transaction(static function () use ($calendar, $catalogItem, $createEntry): void {
                        $alreadyExists = ShoppingListEntry::query()
                            ->inCalendar($calendar)
                            ->where('shopping_item_id', $catalogItem->id)
                            ->where('is_checked', false)
                            ->exists();

                        if (! $alreadyExists) {
                            $createEntry();
                        }
                    });
                });
        } else {
            $createEntry();
        }

        return back();
    }

    /**
     * Update an existing shopping list entry.
     */
    public function update(UpdateListEntryRequest $request, ShoppingListEntry $entry): RedirectResponse
    {
        $this->ensureInCalendar($request, $entry);
        Gate::authorize('update', $entry);

        $entry->update($request->validated());

        return back();
    }

    /**
     * Set or toggle an entry's checked state.
     */
    public function toggle(Request $request, ShoppingListEntry $entry): RedirectResponse
    {
        $this->ensureInCalendar($request, $entry);
        Gate::authorize('update', $entry);

        $validated = $request->validate([
            'is_checked' => ['nullable', 'boolean'],
        ]);

        $checking = array_key_exists('is_checked', $validated) && $validated['is_checked'] !== null
            ? (bool) $validated['is_checked']
            : ! $entry->is_checked;

        if ($checking) {
            ShoppingListEntry::query()
                ->whereKey($entry->id)
                ->where('is_checked', false)
                ->update([
                    'is_checked' => true,
                    'checked_at' => now(),
                    'checked_by_id' => $request->user()->id,
                ]);
        } else {
            ShoppingListEntry::query()
                ->whereKey($entry->id)
                ->where('is_checked', true)
                ->update([
                    'is_checked' => false,
                    'checked_at' => null,
                    'checked_by_id' => null,
                ]);
        }

        return back();
    }

    /**
     * Remove a single entry from the list.
     */
    public function destroy(Request $request, ShoppingListEntry $entry): RedirectResponse
    {
        $this->ensureInCalendar($request, $entry);
        Gate::authorize('delete', $entry);

        $entry->delete();

        return back();
    }

    /**
     * Remove all checked entries from the household's list.
     */
    public function clearChecked(Request $request): RedirectResponse
    {
        $calendar = $this->calendar($request);

        $validated = $request->validate([
            'calendar_id' => ['nullable', 'integer'],
        ]);

        if (isset($validated['calendar_id']) && (int) $validated['calendar_id'] !== $calendar->id) {
            abort(404);
        }

        ShoppingListEntry::query()
            ->inCalendar($calendar)
            ->where('is_checked', true)
            ->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Checked items cleared.'),
        ]);

        return back();
    }
}
