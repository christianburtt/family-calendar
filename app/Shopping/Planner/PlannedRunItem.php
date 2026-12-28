<?php

namespace App\Shopping\Planner;

/**
 * One item inside a planned store run.
 */
final readonly class PlannedRunItem
{
    public function __construct(
        public int $shoppingItemId,
        public string $name,
        public ?string $note = null,
    ) {}

    /**
     * @return array{shopping_item_id: int, name: string, note: string|null}
     */
    public function toArray(): array
    {
        return [
            'shopping_item_id' => $this->shoppingItemId,
            'name' => $this->name,
            'note' => $this->note,
        ];
    }
}
