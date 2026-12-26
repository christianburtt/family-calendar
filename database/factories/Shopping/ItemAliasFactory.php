<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\ShoppingItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ItemAlias>
 */
class ItemAliasFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'calendar_id' => Calendar::factory(),
            'shopping_item_id' => ShoppingItem::factory(),
            'raw_text' => fake()->unique()->randomElement([
                'LAPTE ZUZU 3.5% 1L',
                'PAINE ALB FRANZELA',
                'OUA BIO 6BUC',
                'BRANZA TELEMEA',
                'ROSII CHERRY 500G',
                'CAFEA JACOBS 500G',
            ]),
        ];
    }

    /**
     * Scope the alias to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }

    /**
     * Attach the alias to an existing catalog item and its calendar.
     */
    public function forItem(ShoppingItem $item): static
    {
        return $this->state(fn (): array => [
            'calendar_id' => $item->calendar_id,
            'shopping_item_id' => $item->id,
        ]);
    }
}
