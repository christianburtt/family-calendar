<?php

namespace App\Shopping\Services;

use App\Models\Calendar;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use Illuminate\Support\Carbon;

/**
 * Calculates purchase intervals, due dates, and actionable replenishment
 * suggestions from confirmed receipt history and manual catalog cadences.
 */
class ReplenishmentCadenceService
{
    public function __construct(
        private readonly ShoppingInsightsService $insights,
    ) {}

    /**
     * Compute cadence and urgency info keyed by `shopping_item_id` for every
     * eligible catalog item in the household.
     *
     * @return array<int, CadenceSuggestion>
     */
    public function cadenceForCatalog(Calendar $calendar, ?Carbon $now = null): array
    {
        $referenceNow = ($now ?? Carbon::now())->copy();
        $today = $referenceNow->copy()->startOfDay();

        $items = ShoppingItem::query()
            ->inCalendar($calendar)
            ->with('preferredStore:id,name,color')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $storesById = Store::query()
            ->inCalendar($calendar)
            ->get(['id', 'name', 'color'])
            ->keyBy('id');

        /** @var array<int, true> $onListItemIds */
        $onListItemIds = [];
        ShoppingListEntry::query()
            ->inCalendar($calendar)
            ->where('is_checked', false)
            ->whereNotNull('shopping_item_id')
            ->pluck('shopping_item_id')
            ->each(static function (mixed $itemId) use (&$onListItemIds): void {
                if ($itemId !== null) {
                    $onListItemIds[(int) $itemId] = true;
                }
            });

        $priceSummaries = $this->insights->catalogPriceSummaries($calendar);
        $purchaseDatesByItem = $this->distinctPurchaseDatesByItem($calendar);
        $minPurchases = max(2, (int) config('shopping.replenishment.min_purchases', 2));

        $suggestions = [];

        foreach ($items as $item) {
            $dates = $purchaseDatesByItem[$item->id] ?? [];
            $purchaseCount = count($dates);
            $hasManual = $item->restock_interval_days !== null && $item->restock_interval_days > 0;

            if (! $hasManual && $purchaseCount < $minPurchases) {
                continue;
            }

            if ($hasManual) {
                $intervalDays = (int) $item->restock_interval_days;
                $intervalSource = 'manual';
                $confidence = 'manual';
            } else {
                $intervalDays = $this->medianIntervalDays($dates);
                $intervalSource = 'learned';
                $confidence = $this->learnedConfidence($purchaseCount);
            }

            $lastDate = $purchaseCount > 0 ? $dates[$purchaseCount - 1] : null;
            $lastPurchasedAt = $lastDate?->toDateString();
            $daysSincePurchase = $lastDate !== null ? (int) $lastDate->diffInDays($today, false) : null;

            $nextDueDate = $lastDate?->copy()->addDays($intervalDays);
            $nextDueAt = $nextDueDate?->toDateString();
            $daysUntilDue = $nextDueDate !== null ? (int) $today->diffInDays($nextDueDate, false) : null;

            $urgency = $this->classifyUrgency($daysUntilDue, $intervalDays);
            $reason = $this->formatReason($intervalSource, $intervalDays, $daysSincePurchase);

            $priceSummary = $priceSummaries[$item->id] ?? null;
            $bestPrice = $priceSummary['best_price'] ?? null;
            $rawBestStoreId = $priceSummary['best_store_id'] ?? null;
            $bestPriceStoreName = $priceSummary['best_store_name'] ?? null;
            $currency = $priceSummary['currency'] ?? null;

            $bestStore = $rawBestStoreId !== null
                ? $storesById->get($rawBestStoreId)
                : null;
            $bestPriceStoreId = $bestStore?->id;

            if ($item->preferredStore !== null) {
                $recommendedStoreId = $item->preferredStore->id;
                $recommendedStoreName = $item->preferredStore->name;
                $recommendedStoreColor = $item->preferredStore->color;
            } elseif ($bestStore !== null) {
                $recommendedStoreId = $bestStore->id;
                $recommendedStoreName = $bestStore->name;
                $recommendedStoreColor = $bestStore->color;
            } elseif ($bestPriceStoreName !== null) {
                $recommendedStoreId = null;
                $recommendedStoreName = $bestPriceStoreName;
                $recommendedStoreColor = null;
            } else {
                $recommendedStoreId = null;
                $recommendedStoreName = null;
                $recommendedStoreColor = null;
            }

            $suggestions[$item->id] = new CadenceSuggestion(
                shoppingItemId: $item->id,
                name: $item->name,
                category: $item->category->value,
                categoryLabel: $item->category->label(),
                preferredStoreId: $item->preferredStore?->id,
                preferredStoreName: $item->preferredStore?->name,
                preferredStoreColor: $item->preferredStore?->color,
                recommendedStoreId: $recommendedStoreId,
                recommendedStoreName: $recommendedStoreName,
                recommendedStoreColor: $recommendedStoreColor,
                defaultQuantity: $item->default_quantity !== null ? (float) $item->default_quantity : null,
                defaultUnit: $item->default_unit,
                intervalDays: $intervalDays,
                intervalSource: $intervalSource,
                confidence: $confidence,
                purchaseCount: $purchaseCount,
                lastPurchasedAt: $lastPurchasedAt,
                daysSincePurchase: $daysSincePurchase,
                nextDueAt: $nextDueAt,
                daysUntilDue: $daysUntilDue,
                urgency: $urgency,
                reason: $reason,
                bestPrice: $bestPrice,
                bestPriceStoreId: $bestPriceStoreId,
                bestPriceStoreName: $bestPriceStoreName,
                currency: $currency,
                isSnoozed: $item->isSnoozed($referenceNow),
                snoozedUntil: $item->snoozed_until?->toIso8601String(),
                alreadyOnList: isset($onListItemIds[$item->id]),
            );
        }

        return $suggestions;
    }

    /**
     * Return actionable replenishment suggestions (overdue or due soon, not
     * already on the active list, and not snoozed), ordered most overdue first.
     *
     * @return list<CadenceSuggestion>
     */
    public function dueSuggestions(Calendar $calendar, ?Carbon $now = null): array
    {
        $due = array_values(array_filter(
            $this->cadenceForCatalog($calendar, $now),
            static fn (CadenceSuggestion $suggestion): bool => in_array($suggestion->urgency, ['overdue', 'due_soon'], true)
                && ! $suggestion->alreadyOnList
                && ! $suggestion->isSnoozed,
        ));

        usort($due, static function (CadenceSuggestion $a, CadenceSuggestion $b): int {
            $daysComparison = ($a->daysUntilDue ?? PHP_INT_MAX) <=> ($b->daysUntilDue ?? PHP_INT_MAX);

            if ($daysComparison !== 0) {
                return $daysComparison;
            }

            return strnatcasecmp($a->name, $b->name);
        });

        return $due;
    }

    /**
     * Load chronologically sorted, deduplicated purchase dates (`startOfDay`)
     * per `shopping_item_id` from confirmed, non-ignored receipt lines.
     *
     * @return array<int, list<Carbon>>
     */
    private function distinctPurchaseDatesByItem(Calendar $calendar): array
    {
        $rows = ReceiptLine::query()
            ->select([
                'shopping_receipt_lines.shopping_item_id',
                'shopping_receipts.purchased_at',
                'shopping_receipts.confirmed_at',
            ])
            ->join('shopping_receipts', 'shopping_receipts.id', '=', 'shopping_receipt_lines.shopping_receipt_id')
            ->where('shopping_receipt_lines.calendar_id', $calendar->id)
            ->where('shopping_receipt_lines.is_ignored', false)
            ->whereNotNull('shopping_receipt_lines.shopping_item_id')
            ->where('shopping_receipts.calendar_id', $calendar->id)
            ->where('shopping_receipts.status', ReceiptStatus::Confirmed->value)
            ->get();

        /** @var array<int, array<string, Carbon>> $uniqueDates */
        $uniqueDates = [];

        foreach ($rows as $row) {
            /** @var string|null $rawDate */
            $rawDate = $row->getAttribute('purchased_at') ?? $row->getAttribute('confirmed_at');

            if ($rawDate === null) {
                continue;
            }

            $date = Carbon::parse($rawDate)->startOfDay();
            $dateKey = $date->toDateString();
            $itemId = (int) $row->shopping_item_id;

            $uniqueDates[$itemId][$dateKey] = $date;
        }

        $sorted = [];

        foreach ($uniqueDates as $itemId => $dateMap) {
            ksort($dateMap);
            $sorted[$itemId] = array_values($dateMap);
        }

        return $sorted;
    }

    /**
     * Compute the median day gap across consecutive purchase dates, clamped >= 1.
     *
     * @param  list<Carbon>  $dates
     */
    private function medianIntervalDays(array $dates): int
    {
        $gaps = [];
        $count = count($dates);

        for ($i = 1; $i < $count; $i++) {
            $gaps[] = (int) $dates[$i - 1]->diffInDays($dates[$i]);
        }

        sort($gaps);
        $gapCount = count($gaps);
        $mid = intdiv($gapCount, 2);

        if ($gapCount % 2 === 1) {
            $median = $gaps[$mid];
        } else {
            $median = (int) round(($gaps[$mid - 1] + $gaps[$mid]) / 2);
        }

        return max(1, $median);
    }

    /**
     * Map the number of distinct purchase dates to a learned confidence tier.
     */
    private function learnedConfidence(int $purchaseCount): string
    {
        if ($purchaseCount >= 5) {
            return 'high';
        }

        if ($purchaseCount >= 3) {
            return 'medium';
        }

        return 'low';
    }

    /**
     * Classify urgency from days until due and configured lead-time bounds.
     */
    private function classifyUrgency(?int $daysUntilDue, int $intervalDays): string
    {
        if ($daysUntilDue === null) {
            return 'ok';
        }

        if ($daysUntilDue <= 0) {
            return 'overdue';
        }

        $minLeadDays = (int) config('shopping.replenishment.min_lead_days', 2);
        $maxLeadDays = (int) config('shopping.replenishment.max_lead_days', 5);
        $leadRatio = (float) config('shopping.replenishment.lead_ratio', 0.2);
        $leadDays = min($maxLeadDays, max($minLeadDays, (int) round($intervalDays * $leadRatio)));

        if ($daysUntilDue <= $leadDays) {
            return 'due_soon';
        }

        return 'ok';
    }

    /**
     * Build a human-readable explanation for why an item is suggested.
     */
    private function formatReason(string $intervalSource, int $intervalDays, ?int $daysSincePurchase): string
    {
        $every = $intervalDays === 1 ? '1 day' : "{$intervalDays} days";

        if ($intervalSource === 'manual') {
            return "Manual cadence: every {$every}";
        }

        $boughtAgo = match (true) {
            $daysSincePurchase === null => 'recently',
            $daysSincePurchase === 0 => 'today',
            $daysSincePurchase === 1 => '1 day ago',
            $daysSincePurchase < 0 => 'recently',
            default => "{$daysSincePurchase} days ago",
        };

        return "Last bought {$boughtAgo} · usually every {$every}";
    }
}
