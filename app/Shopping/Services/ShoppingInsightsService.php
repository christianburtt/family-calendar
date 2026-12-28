<?php

namespace App\Shopping\Services;

use App\Models\Calendar;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Computes household shopping spend summaries and per-item price history
 * from confirmed receipts.
 */
class ShoppingInsightsService
{
    /**
     * Aggregate confirmed receipt spending over the last N months,
     * grouped by currency and month (`Y-m`) and broken down by store.
     *
     * @return array<string, list<array{
     *     month: string,
     *     total: float,
     *     receipt_count: int,
     *     stores: list<array{
     *         id: int|null,
     *         name: string,
     *         color: string|null,
     *         total: float,
     *         receipt_count: int
     *     }>
     * }>>
     */
    public function monthlySpend(Calendar $calendar, int $months = 6): array
    {
        $windowMonths = max(1, $months);
        $cutoff = Carbon::now()->startOfMonth()->subMonths($windowMonths - 1);

        $receipts = Receipt::query()
            ->inCalendar($calendar)
            ->where('status', ReceiptStatus::Confirmed)
            ->with('store:id,name,color')
            ->where(function ($query) use ($cutoff): void {
                $query->whereDate('purchased_at', '>=', $cutoff->toDateString())
                    ->orWhere(function ($fallback) use ($cutoff): void {
                        $fallback->whereNull('purchased_at')
                            ->where('confirmed_at', '>=', $cutoff);
                    });
            })
            ->get();

        /** @var array<string, array<string, array{month: string, total: float, receipt_count: int, stores: array<string, array{id: int|null, name: string, color: string|null, total: float, receipt_count: int}>}>> $grouped */
        $grouped = [];

        foreach ($receipts as $receipt) {
            $effectiveDate = $receipt->purchased_at ?? $receipt->confirmed_at;

            if ($effectiveDate === null) {
                continue;
            }

            $currency = strtoupper($receipt->currency ?: (string) config('shopping.default_currency', 'RON'));
            $monthKey = $effectiveDate->format('Y-m');
            $amount = (float) ($receipt->total_amount ?? 0);

            if (! isset($grouped[$currency][$monthKey])) {
                $grouped[$currency][$monthKey] = [
                    'month' => $monthKey,
                    'total' => 0.0,
                    'receipt_count' => 0,
                    'stores' => [],
                ];
            }

            $grouped[$currency][$monthKey]['total'] = round($grouped[$currency][$monthKey]['total'] + $amount, 2);
            $grouped[$currency][$monthKey]['receipt_count']++;

            $storeId = $receipt->store?->id;
            $storeName = $receipt->store->name ?? ($receipt->store_name_raw ?: __('Unknown store'));
            $storeColor = $receipt->store?->color;
            $storeKey = $storeId !== null ? 'id:'.$storeId : 'raw:'.$storeName;

            if (! isset($grouped[$currency][$monthKey]['stores'][$storeKey])) {
                $grouped[$currency][$monthKey]['stores'][$storeKey] = [
                    'id' => $storeId,
                    'name' => $storeName,
                    'color' => $storeColor,
                    'total' => 0.0,
                    'receipt_count' => 0,
                ];
            }

            $grouped[$currency][$monthKey]['stores'][$storeKey]['total'] = round(
                $grouped[$currency][$monthKey]['stores'][$storeKey]['total'] + $amount,
                2,
            );
            $grouped[$currency][$monthKey]['stores'][$storeKey]['receipt_count']++;
        }

        $result = [];

        foreach ($grouped as $currency => $monthsMap) {
            krsort($monthsMap);

            $monthList = [];
            foreach ($monthsMap as $monthData) {
                $stores = array_values($monthData['stores']);
                usort($stores, fn (array $a, array $b): int => $b['total'] <=> $a['total']);

                $monthData['stores'] = $stores;
                $monthList[] = $monthData;
            }

            $result[$currency] = $monthList;
        }

        return $result;
    }

    /**
     * Return confirmed, non-ignored receipt lines for a catalog item ordered
     * by purchase date descending, along with best and last price summaries.
     *
     * @return array{
     *     entries: list<array{
     *         id: int,
     *         receipt_id: int,
     *         date: string|null,
     *         store: array{id: int|null, name: string, color: string|null}|null,
     *         quantity: float,
     *         unit: string|null,
     *         unit_price: float|null,
     *         line_total: float|null,
     *         currency: string
     *     }>,
     *     best_price: array{
     *         price: float,
     *         currency: string,
     *         date: string|null,
     *         store_name: string|null,
     *         store_color: string|null,
     *         unit: string|null
     *     }|null,
     *     last_price: array{
     *         price: float,
     *         currency: string,
     *         date: string|null,
     *         store_name: string|null,
     *         store_color: string|null,
     *         unit: string|null
     *     }|null
     * }
     */
    public function itemPriceHistory(Calendar $calendar, ShoppingItem $item): array
    {
        $lines = $this->confirmedLinesQuery($calendar)
            ->where('shopping_receipt_lines.shopping_item_id', $item->id)
            ->with(['receipt.store:id,name,color'])
            ->get();

        $entries = [];
        $pricedEntries = [];

        foreach ($lines as $line) {
            $receipt = $line->receipt;

            if ($receipt === null) {
                continue;
            }

            $effectiveDate = ($receipt->purchased_at ?? $receipt->confirmed_at)?->format('Y-m-d');
            $currency = strtoupper($receipt->currency ?: (string) config('shopping.default_currency', 'RON'));
            $unitPrice = $line->unit_price !== null ? (float) $line->unit_price : null;
            $lineTotal = $line->line_total !== null ? (float) $line->line_total : null;

            $store = null;
            if ($receipt->store !== null) {
                $store = [
                    'id' => $receipt->store->id,
                    'name' => $receipt->store->name,
                    'color' => $receipt->store->color,
                ];
            } elseif ($receipt->store_name_raw !== null && $receipt->store_name_raw !== '') {
                $store = [
                    'id' => null,
                    'name' => $receipt->store_name_raw,
                    'color' => null,
                ];
            }

            $entries[] = [
                'id' => $line->id,
                'receipt_id' => $receipt->id,
                'date' => $effectiveDate,
                'store' => $store,
                'quantity' => (float) $line->quantity,
                'unit' => $line->unit,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'currency' => $currency,
            ];

            $comparablePrice = $this->effectiveUnitPrice($line);
            if ($comparablePrice !== null) {
                $pricedEntries[] = [
                    'price' => $comparablePrice,
                    'currency' => $currency,
                    'date' => $effectiveDate,
                    'store_name' => $store['name'] ?? null,
                    'store_color' => $store['color'] ?? null,
                    'unit' => $line->unit,
                ];
            }
        }

        $lastPrice = $pricedEntries[0] ?? null;
        $bestPrice = $this->pickBestPrice($pricedEntries, $lastPrice['currency'] ?? null);

        return [
            'entries' => $entries,
            'best_price' => $bestPrice,
            'last_price' => $lastPrice,
        ];
    }

    /**
     * Build a map keyed by `shopping_item_id` with last/best price, best store
     * id/name, and currency for Catalog price badges and cadence enrichment.
     *
     * @return array<int, array{
     *     last_price: float,
     *     best_price: float,
     *     best_store_id: int|null,
     *     best_store_name: string|null,
     *     currency: string
     * }>
     */
    public function catalogPriceSummaries(Calendar $calendar): array
    {
        $lines = $this->confirmedLinesQuery($calendar)
            ->whereNotNull('shopping_receipt_lines.shopping_item_id')
            ->with(['receipt.store:id,name'])
            ->get();

        /** @var Collection<int, Collection<int, ReceiptLine>> $grouped */
        $grouped = $lines->groupBy('shopping_item_id');

        $summaries = [];

        foreach ($grouped as $itemId => $itemLines) {
            $priced = [];

            foreach ($itemLines as $line) {
                $receipt = $line->receipt;
                if ($receipt === null) {
                    continue;
                }

                $comparablePrice = $this->effectiveUnitPrice($line);

                if ($comparablePrice === null) {
                    continue;
                }

                $priced[] = [
                    'price' => $comparablePrice,
                    'currency' => strtoupper($receipt->currency ?: (string) config('shopping.default_currency', 'RON')),
                    'date' => ($receipt->purchased_at ?? $receipt->confirmed_at)?->format('Y-m-d'),
                    'store_id' => $receipt->store_id,
                    'store_name' => $receipt->store->name ?? ($receipt->store_name_raw ?: null),
                    'store_color' => null,
                    'unit' => $line->unit,
                ];
            }

            if ($priced === []) {
                continue;
            }

            $last = $priced[0];
            $best = $this->pickBestPrice($priced, $last['currency']);

            if ($best === null) {
                continue;
            }

            $summaries[(int) $itemId] = [
                'last_price' => $last['price'],
                'best_price' => $best['price'],
                'best_store_id' => $best['store_id'] ?? null,
                'best_store_name' => $best['store_name'],
                'currency' => $last['currency'],
            ];
        }

        return $summaries;
    }

    /**
     * Base query for confirmed, non-ignored receipt lines ordered newest-first.
     *
     * @return Builder<ReceiptLine>
     */
    private function confirmedLinesQuery(Calendar $calendar)
    {
        return ReceiptLine::query()
            ->select('shopping_receipt_lines.*')
            ->join('shopping_receipts', 'shopping_receipts.id', '=', 'shopping_receipt_lines.shopping_receipt_id')
            ->where('shopping_receipt_lines.calendar_id', $calendar->id)
            ->where('shopping_receipt_lines.is_ignored', false)
            ->where('shopping_receipts.calendar_id', $calendar->id)
            ->where('shopping_receipts.status', ReceiptStatus::Confirmed->value)
            ->orderByRaw('COALESCE(shopping_receipts.purchased_at, shopping_receipts.confirmed_at, shopping_receipts.created_at) DESC')
            ->orderByDesc('shopping_receipts.id')
            ->orderByDesc('shopping_receipt_lines.id');
    }

    /**
     * Derive a comparable per-unit price from `unit_price` or `line_total / quantity`.
     */
    private function effectiveUnitPrice(ReceiptLine $line): ?float
    {
        if ($line->unit_price !== null) {
            return (float) $line->unit_price;
        }

        $quantity = (float) $line->quantity;

        if ($line->line_total !== null && $quantity > 0) {
            return round((float) $line->line_total / $quantity, 2);
        }

        return null;
    }

    /**
     * Pick the lowest price entry in the target currency (preferring most recent on ties).
     *
     * @param  list<array{price: float, currency: string, date: string|null, store_id?: int|null, store_name: string|null, store_color: string|null, unit: string|null}>  $entries
     * @return array{price: float, currency: string, date: string|null, store_id?: int|null, store_name: string|null, store_color: string|null, unit: string|null}|null
     */
    private function pickBestPrice(array $entries, ?string $currency): ?array
    {
        $best = null;

        foreach ($entries as $entry) {
            if ($currency !== null && $entry['currency'] !== $currency) {
                continue;
            }

            if ($best === null || $entry['price'] < $best['price']) {
                $best = $entry;
            }
        }

        return $best;
    }
}
