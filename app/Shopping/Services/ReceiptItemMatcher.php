<?php

namespace App\Shopping\Services;

use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use App\Support\TextFolding;
use Illuminate\Support\Collection;

/**
 * Matches extracted receipt stores and line labels against household records.
 */
final class ReceiptItemMatcher
{
    /**
     * Match an extracted store name against the household's stores.
     *
     * Prefers an exact folded match, then falls back to the longest household
     * store name contained inside the raw receipt header (e.g. "KAUFLAND ROMANIA").
     */
    public function matchStore(int $calendarId, ?string $rawStoreName): ?Store
    {
        $foldedRaw = TextFolding::fold($rawStoreName);

        if ($foldedRaw === '') {
            return null;
        }

        $stores = Store::query()
            ->inCalendar($calendarId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        foreach ($stores as $store) {
            if (TextFolding::fold($store->name) === $foldedRaw) {
                return $store;
            }
        }

        $bestMatch = null;
        $bestLength = 0;

        foreach ($stores as $store) {
            $foldedStore = TextFolding::fold($store->name);

            if ($foldedStore !== '' && str_contains($foldedRaw, $foldedStore)) {
                $length = mb_strlen($foldedStore);

                if ($length > $bestLength) {
                    $bestLength = $length;
                    $bestMatch = $store;
                }
            }
        }

        return $bestMatch;
    }

    /**
     * Match one receipt line against learned aliases first, then catalog items.
     */
    public function matchLine(int $calendarId, string $rawName, ?string $normalizedName = null): ?ShoppingItem
    {
        $aliases = ItemAlias::query()
            ->inCalendar($calendarId)
            ->with('item')
            ->get()
            ->keyBy('folded_text');

        $items = ShoppingItem::query()
            ->inCalendar($calendarId)
            ->get();

        return $this->matchUsingPreloaded($aliases, $items, $rawName, $normalizedName);
    }

    /**
     * Match many receipt lines in one pass without N+1 queries.
     *
     * @param  list<array{raw_name: string, normalized_name: string|null}>  $lines
     * @return list<ShoppingItem|null>
     */
    public function matchLines(int $calendarId, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $aliases = ItemAlias::query()
            ->inCalendar($calendarId)
            ->with('item')
            ->get()
            ->keyBy('folded_text');

        $items = ShoppingItem::query()
            ->inCalendar($calendarId)
            ->get();

        $matched = [];

        foreach ($lines as $line) {
            $matched[] = $this->matchUsingPreloaded(
                $aliases,
                $items,
                $line['raw_name'],
                $line['normalized_name'],
            );
        }

        return $matched;
    }

    /**
     * @param  Collection<string, ItemAlias>  $aliasesByFolded
     * @param  Collection<int, ShoppingItem>  $items
     */
    private function matchUsingPreloaded(
        Collection $aliasesByFolded,
        Collection $items,
        string $rawName,
        ?string $normalizedName,
    ): ?ShoppingItem {
        $foldedRaw = TextFolding::fold($rawName);
        $foldedNormalized = TextFolding::fold($normalizedName);

        if ($foldedRaw !== '' && $aliasesByFolded->has($foldedRaw)) {
            return $aliasesByFolded->get($foldedRaw)?->item;
        }

        if ($foldedNormalized !== '' && $aliasesByFolded->has($foldedNormalized)) {
            return $aliasesByFolded->get($foldedNormalized)?->item;
        }

        foreach ($items as $item) {
            $foldedItem = TextFolding::fold($item->name);

            if ($foldedItem === '') {
                continue;
            }

            if ($foldedItem === $foldedRaw || ($foldedNormalized !== '' && $foldedItem === $foldedNormalized)) {
                return $item;
            }
        }

        return null;
    }
}
