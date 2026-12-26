<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ShoppingListEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShoppingListEntry>
 */
class ShoppingListEntryFactory extends Factory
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
            'shopping_item_id' => null,
            'store_id' => null,
            'name' => fake()->randomElement(['Lapte', 'Pâine', 'Ouă', 'Roșii', 'Apă plată']),
            'category' => fake()->randomElement(ShoppingCategory::cases()),
            'quantity' => 1,
            'unit' => 'buc',
            'notes' => null,
            'is_checked' => false,
            'checked_at' => null,
            'checked_by_id' => null,
            'added_by_id' => User::factory(),
        ];
    }

    /**
     * Scope the entry to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }

    /**
     * Mark the entry as checked off.
     */
    public function checked(?User $user = null): static
    {
        return $this->state(fn (): array => [
            'is_checked' => true,
            'checked_at' => now(),
            'checked_by_id' => $user?->id,
        ]);
    }
}
