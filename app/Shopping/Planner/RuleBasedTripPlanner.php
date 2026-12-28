<?php

namespace App\Shopping\Planner;

/**
 * Deterministic trip planner grouping due items by preferred store, then best price.
 */
class RuleBasedTripPlanner implements TripPlanner
{
    /**
     * @return list<PlannedStoreRun>
     */
    public function plan(TripPlanInput $input): array
    {
        $eligibleItems = array_values(array_filter(
            $input->items,
            static fn (array $item): bool => ! $item['already_on_list'],
        ));

        if ($eligibleItems === []) {
            return [];
        }

        /** @var array<int, array{id: int, name: string, color: string|null}> $storesById */
        $storesById = [];
        foreach ($input->stores as $store) {
            $storesById[$store['id']] = $store;
        }

        /** @var array<int|string, array{
         *     store: array{id: int, name: string, color: string|null}|null,
         *     items: list<PlannedRunItem>,
         *     preferred_count: int,
         *     best_price_count: int,
         *     has_overdue: bool,
         * }> $groups */
        $groups = [];

        foreach ($eligibleItems as $item) {
            $preferredStoreId = $item['preferred_store_id'];
            $bestPriceStoreId = $item['best_price_store_id'];

            if ($preferredStoreId !== null && isset($storesById[$preferredStoreId])) {
                $targetStoreId = $preferredStoreId;
                $matchType = 'preferred';
            } elseif ($bestPriceStoreId !== null && isset($storesById[$bestPriceStoreId])) {
                $targetStoreId = $bestPriceStoreId;
                $matchType = 'best_price';
            } else {
                $targetStoreId = null;
                $matchType = 'unassigned';
            }

            $groupKey = $targetStoreId ?? 'any';

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'store' => $targetStoreId !== null ? $storesById[$targetStoreId] : null,
                    'items' => [],
                    'preferred_count' => 0,
                    'best_price_count' => 0,
                    'has_overdue' => false,
                ];
            }

            if ($matchType === 'preferred') {
                $groups[$groupKey]['preferred_count']++;
            } elseif ($matchType === 'best_price') {
                $groups[$groupKey]['best_price_count']++;
            }

            if ($item['urgency'] === 'overdue') {
                $groups[$groupKey]['has_overdue'] = true;
            }

            $note = null;
            if ($matchType === 'best_price' && $item['best_price'] !== null) {
                $currency = $item['currency'] ?? 'RON';
                $note = sprintf('Best recent price: %s %s', number_format((float) $item['best_price'], 2, '.', ''), $currency);
            }

            $groups[$groupKey]['items'][] = new PlannedRunItem(
                shoppingItemId: $item['shopping_item_id'],
                name: $item['name'],
                note: $note,
            );
        }

        $runs = [];

        foreach ($input->stores as $store) {
            if (! isset($groups[$store['id']])) {
                continue;
            }

            $runs[] = $this->buildRun($groups[$store['id']]);
        }

        if (isset($groups['any'])) {
            $runs[] = $this->buildRun($groups['any']);
        }

        return $runs;
    }

    /**
     * @param  array{
     *     store: array{id: int, name: string, color: string|null}|null,
     *     items: list<PlannedRunItem>,
     *     preferred_count: int,
     *     best_price_count: int,
     *     has_overdue: bool,
     * }  $group
     */
    private function buildRun(array $group): PlannedStoreRun
    {
        $store = $group['store'];
        $count = count($group['items']);
        $noun = $count === 1 ? 'item' : 'items';

        if ($store === null) {
            $reason = "No preferred store for {$count} {$noun}";
        } elseif ($group['best_price_count'] === 0) {
            $reason = "Preferred store for {$count} {$noun}";
        } elseif ($group['preferred_count'] === 0) {
            $reason = "Best recent price for {$count} {$noun}";
        } else {
            $reason = "Preferred store for {$group['preferred_count']} and best price for {$group['best_price_count']}";
        }

        return new PlannedStoreRun(
            storeId: $store['id'] ?? null,
            storeName: $store['name'] ?? 'Any store',
            storeColor: $store['color'] ?? null,
            reason: $reason,
            suggestedDay: $group['has_overdue'] ? 'Today' : 'Soon',
            items: $group['items'],
        );
    }
}
