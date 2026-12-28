<?php

namespace App\Shopping\Planner;

/**
 * A recommended store trip grouping one or more due items.
 */
final readonly class PlannedStoreRun
{
    /**
     * @param  list<PlannedRunItem>  $items
     */
    public function __construct(
        public ?int $storeId,
        public string $storeName,
        public ?string $storeColor,
        public string $reason,
        public string $suggestedDay,
        public array $items,
    ) {}

    /**
     * @return array{
     *     store_id: int|null,
     *     store_name: string,
     *     store_color: string|null,
     *     reason: string,
     *     suggested_day: string,
     *     items: list<array{shopping_item_id: int, name: string, note: string|null}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'store_id' => $this->storeId,
            'store_name' => $this->storeName,
            'store_color' => $this->storeColor,
            'reason' => $this->reason,
            'suggested_day' => $this->suggestedDay,
            'items' => array_map(
                static fn (PlannedRunItem $item): array => $item->toArray(),
                $this->items,
            ),
        ];
    }
}
