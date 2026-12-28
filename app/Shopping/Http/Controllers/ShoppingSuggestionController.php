<?php

namespace App\Shopping\Http\Controllers;

use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Http\Requests\AcceptStoreRunRequest;
use App\Shopping\Http\Requests\AcceptSuggestionRequest;
use App\Shopping\Http\Requests\PlanTripRequest;
use App\Shopping\Http\Requests\SnoozeSuggestionRequest;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Planner\PlannedStoreRun;
use App\Shopping\Planner\TripPlanInput;
use App\Shopping\Planner\TripPlannerManager;
use App\Shopping\Services\CadenceSuggestion;
use App\Shopping\Services\ReplenishmentCadenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Handles replenishment suggestion actions and on-demand trip planning.
 */
class ShoppingSuggestionController extends ShoppingController
{
    /**
     * Idempotently add a suggested item to the household's active shopping list.
     */
    public function accept(
        AcceptSuggestionRequest $request,
        ShoppingItem $item,
        ReplenishmentCadenceService $cadence,
    ): RedirectResponse {
        $this->ensureInCalendar($request, $item);
        Gate::authorize('update', $item);

        $calendar = $this->calendar($request);
        $validated = $request->validated();

        if (isset($validated['store_id'])) {
            $storeId = (int) $validated['store_id'];
        } else {
            $suggestion = $cadence->cadenceForCatalog($calendar)[$item->id] ?? null;
            $storeId = $suggestion->recommendedStoreId ?? $item->preferred_store_id;
        }

        $userId = $request->user()->id;

        /** @var bool $added */
        $added = Cache::lock('shopping:calendar:'.$calendar->id.':list', 10)
            ->block(5, function () use ($calendar, $item, $storeId, $userId): bool {
                return DB::transaction(function () use ($calendar, $item, $storeId, $userId): bool {
                    $alreadyExists = ShoppingListEntry::query()
                        ->inCalendar($calendar)
                        ->where('shopping_item_id', $item->id)
                        ->where('is_checked', false)
                        ->exists();

                    if (! $alreadyExists) {
                        ShoppingListEntry::create([
                            'calendar_id' => $calendar->id,
                            'shopping_item_id' => $item->id,
                            'store_id' => $storeId,
                            'name' => $item->name,
                            'category' => $item->category,
                            'quantity' => $item->default_quantity ?? 1,
                            'unit' => $item->default_unit,
                            'is_checked' => false,
                            'added_by_id' => $userId,
                        ]);
                    }

                    if ($item->snoozed_until !== null) {
                        $item->forceFill(['snoozed_until' => null])->save();
                    }

                    return ! $alreadyExists;
                });
            });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $added
                ? __('Added :name to the shopping list.', ['name' => $item->name])
                : __(':name is already on the shopping list.', ['name' => $item->name]),
        ]);

        return back();
    }

    /**
     * Idempotently add multiple suggested items (or a planned store run) to the active list.
     */
    public function acceptBulk(
        AcceptStoreRunRequest $request,
        ReplenishmentCadenceService $cadence,
    ): RedirectResponse {
        $calendar = $this->calendar($request);
        $validated = $request->validated();

        /** @var list<int> $itemIds */
        $itemIds = array_values(array_unique(array_map('intval', $validated['item_ids'])));
        $hasExplicitStore = array_key_exists('store_id', $validated);
        $explicitStoreId = $hasExplicitStore && $validated['store_id'] !== null
            ? (int) $validated['store_id']
            : null;
        $userId = $request->user()->id;

        /** @var int $addedCount */
        $addedCount = Cache::lock('shopping:calendar:'.$calendar->id.':list', 10)
            ->block(5, function () use ($calendar, $itemIds, $hasExplicitStore, $explicitStoreId, $cadence, $userId): int {
                return DB::transaction(function () use ($calendar, $itemIds, $hasExplicitStore, $explicitStoreId, $cadence, $userId): int {
                    $items = ShoppingItem::query()
                        ->inCalendar($calendar)
                        ->whereIn('id', $itemIds)
                        ->get()
                        ->keyBy('id');

                    /** @var array<int, CadenceSuggestion> $dueById */
                    $dueById = [];
                    foreach ($cadence->dueSuggestions($calendar) as $suggestion) {
                        $dueById[$suggestion->shoppingItemId] = $suggestion;
                    }

                    $count = 0;

                    foreach ($itemIds as $itemId) {
                        $item = $items->get($itemId);

                        if (! $item instanceof ShoppingItem) {
                            continue;
                        }

                        $item->setRelation('calendar', $calendar);
                        Gate::authorize('update', $item);

                        if (! isset($dueById[$item->id])) {
                            continue;
                        }

                        $storeId = $hasExplicitStore
                            ? $explicitStoreId
                            : ($dueById[$item->id]->recommendedStoreId ?? $item->preferred_store_id);

                        ShoppingListEntry::create([
                            'calendar_id' => $calendar->id,
                            'shopping_item_id' => $item->id,
                            'store_id' => $storeId,
                            'name' => $item->name,
                            'category' => $item->category,
                            'quantity' => $item->default_quantity ?? 1,
                            'unit' => $item->default_unit,
                            'is_checked' => false,
                            'added_by_id' => $userId,
                        ]);

                        $count++;
                    }

                    return $count;
                });
            });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => trans_choice(
                '{0} All selected items are already on the shopping list.|{1} Added 1 item to the shopping list.|[2,*] Added :count items to the shopping list.',
                $addedCount,
                ['count' => $addedCount],
            ),
        ]);

        return back();
    }

    /**
     * Snooze a replenishment suggestion for a number of days.
     */
    public function snooze(SnoozeSuggestionRequest $request, ShoppingItem $item): RedirectResponse
    {
        $this->ensureInCalendar($request, $item);
        Gate::authorize('update', $item);

        $validated = $request->validated();
        $days = isset($validated['days'])
            ? (int) $validated['days']
            : (int) config('shopping.replenishment.default_snooze_days', 7);

        $item->forceFill([
            'snoozed_until' => now()->addDays($days),
        ])->save();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => trans_choice(
                '{1} Snoozed :name for 1 day.|[2,*] Snoozed :name for :count days.',
                $days,
                ['name' => $item->name, 'count' => $days],
            ),
        ]);

        return back();
    }

    /**
     * Group due replenishment suggestions into recommended store runs.
     */
    public function planTrips(
        PlanTripRequest $request,
        ReplenishmentCadenceService $cadence,
        TripPlannerManager $planner,
    ): JsonResponse {
        $calendar = $this->calendar($request);

        $stores = [];
        foreach (Store::query()->inCalendar($calendar)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'color']) as $store) {
            $stores[] = [
                'id' => $store->id,
                'name' => $store->name,
                'color' => $store->color,
            ];
        }

        $dueSuggestions = $cadence->dueSuggestions($calendar);

        $items = array_map(static fn (CadenceSuggestion $suggestion): array => [
            'shopping_item_id' => $suggestion->shoppingItemId,
            'name' => $suggestion->name,
            'category' => $suggestion->category,
            'preferred_store_id' => $suggestion->preferredStoreId,
            'best_price_store_id' => $suggestion->bestPriceStoreId,
            'best_price' => $suggestion->bestPrice,
            'currency' => $suggestion->currency,
            'urgency' => $suggestion->urgency,
            'days_until_due' => $suggestion->daysUntilDue,
            'default_quantity' => $suggestion->defaultQuantity,
            'default_unit' => $suggestion->defaultUnit,
            'already_on_list' => $suggestion->alreadyOnList,
        ], $dueSuggestions);

        $runs = $planner->driver()->plan(new TripPlanInput(
            stores: $stores,
            items: $items,
        ));

        return response()->json([
            'runs' => array_map(
                static fn (PlannedStoreRun $run): array => $run->toArray(),
                $runs,
            ),
            'calendar_id' => $calendar->id,
        ]);
    }
}
