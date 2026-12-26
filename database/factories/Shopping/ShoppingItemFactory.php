<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ShoppingItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShoppingItem>
 */
class ShoppingItemFactory extends Factory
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
            'preferred_store_id' => null,
            'name' => fake()->randomElement(['Lapte', 'Pâine', 'Ouă', 'Brânză', 'Mere', 'Cafea']),
            'category' => fake()->randomElement(ShoppingCategory::cases()),
            'default_quantity' => 1,
            'default_unit' => 'buc',
            'restock_interval_days' => null,
            'notes' => null,
            'created_by_id' => User::factory(),
        ];
    }

    /**
     * Scope the item to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }
}
