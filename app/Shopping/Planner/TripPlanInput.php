<?php

namespace App\Shopping\Planner;

/**
 * Input payload for planning shopping store runs.
 */
final readonly class TripPlanInput
{
    /**
     * @param  list<array{id: int, name: string, color: string|null}>  $stores
     * @param  list<array{
     *     shopping_item_id: int,
     *     name: string,
     *     category: string|null,
     *     preferred_store_id: int|null,
     *     best_price_store_id: int|null,
     *     best_price: float|int|null,
     *     currency: string|null,
     *     urgency: string,
     *     days_until_due: int|null,
     *     default_quantity: float|int|null,
     *     default_unit: string|null,
     *     already_on_list: bool,
     * }>  $items
     */
    public function __construct(
        public array $stores = [],
        public array $items = [],
    ) {}
}
