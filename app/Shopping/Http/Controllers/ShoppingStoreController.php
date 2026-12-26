<?php

namespace App\Shopping\Http\Controllers;

use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Http\Requests\StoreStoreRequest;
use App\Shopping\Http\Requests\UpdateStoreRequest;
use App\Shopping\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages the household's preferred stores.
 */
class ShoppingStoreController extends ShoppingController
{
    /**
     * List the household's stores.
     */
    public function index(Request $request): Response
    {
        $calendar = $this->calendar($request);

        $stores = Store::query()
            ->inCalendar($calendar)
            ->withCount(['preferredItems', 'listEntries'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'color' => $store->color,
                'sort_order' => $store->sort_order,
                'preferred_items_count' => $store->preferred_items_count,
                'list_entries_count' => $store->list_entries_count,
            ]);

        return Inertia::render('shopping/Stores', [
            'stores' => $stores,
            'palette' => StoreStoreRequest::palette(),
        ]);
    }

    /**
     * Create a new store for the household.
     */
    public function store(StoreStoreRequest $request): RedirectResponse
    {
        $calendar = $this->calendar($request);
        $validated = $request->validated();

        Store::create([
            'calendar_id' => $calendar->id,
            'name' => $validated['name'],
            'color' => $validated['color'],
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Store added.'),
        ]);

        return back();
    }

    /**
     * Update an existing store.
     */
    public function update(UpdateStoreRequest $request, Store $store): RedirectResponse
    {
        $this->ensureInCalendar($request, $store);
        Gate::authorize('update', $store);

        $validated = $request->validated();

        $store->update([
            'name' => $validated['name'],
            'color' => $validated['color'],
            'sort_order' => $validated['sort_order'] ?? $store->sort_order,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Store updated.'),
        ]);

        return back();
    }

    /**
     * Delete a store. Linked items and list entries keep their data with null store.
     */
    public function destroy(Request $request, Store $store): RedirectResponse
    {
        $this->ensureInCalendar($request, $store);
        Gate::authorize('delete', $store);

        $store->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Store deleted.'),
        ]);

        return back();
    }
}
