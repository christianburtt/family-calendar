<?php

namespace App\Shopping\Http\Controllers;

use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Services\ShoppingInsightsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Serves household shopping spend summaries and per-item price history.
 */
class ShoppingInsightsController extends ShoppingController
{
    public function __construct(
        private readonly ShoppingInsightsService $insights,
    ) {}

    /**
     * Show monthly spend by store and searchable per-item price history.
     */
    public function index(Request $request): Response
    {
        $calendar = $this->calendar($request);
        $summaries = $this->insights->catalogPriceSummaries($calendar);

        $items = ShoppingItem::query()
            ->inCalendar($calendar)
            ->orderBy('name')
            ->get()
            ->map(fn (ShoppingItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'category' => $item->category->value,
                'category_label' => $item->category->label(),
                'default_unit' => $item->default_unit,
                'price_summary' => $summaries[$item->id] ?? null,
            ]);

        $selectedItemPayload = null;
        $itemHistory = null;

        $selectedItemId = $request->integer('item');
        if ($selectedItemId > 0) {
            $selectedItem = ShoppingItem::query()
                ->inCalendar($calendar)
                ->findOrFail($selectedItemId);

            $selectedItemPayload = [
                'id' => $selectedItem->id,
                'name' => $selectedItem->name,
                'category' => $selectedItem->category->value,
                'category_label' => $selectedItem->category->label(),
                'default_unit' => $selectedItem->default_unit,
            ];
            $itemHistory = $this->insights->itemPriceHistory($calendar, $selectedItem);
        }

        return Inertia::render('shopping/Insights', [
            'monthlySpend' => $this->insights->monthlySpend($calendar),
            'items' => $items,
            'selectedItem' => $selectedItemPayload,
            'itemHistory' => $itemHistory,
            'defaultCurrency' => (string) config('shopping.default_currency', 'RON'),
        ]);
    }

    /**
     * Return price history for a single catalog item as JSON.
     */
    public function itemHistory(Request $request, ShoppingItem $item): JsonResponse
    {
        $this->ensureInCalendar($request, $item);
        Gate::authorize('view', $item);

        $calendar = $this->calendar($request);

        return response()->json([
            'item' => [
                'id' => $item->id,
                'name' => $item->name,
                'category' => $item->category->value,
                'category_label' => $item->category->label(),
                'default_unit' => $item->default_unit,
            ],
            'history' => $this->insights->itemPriceHistory($calendar, $item),
        ]);
    }
}
