<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Shopping\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Store>
 */
class StoreFactory extends Factory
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
            'name' => fake()->randomElement(['Kaufland', 'Lidl', 'Mega Image', 'Carrefour', 'Auchan', 'Profi']),
            'color' => fake()->randomElement(['#2563eb', '#dc2626', '#16a34a', '#ea580c', '#7c3aed']),
            'sort_order' => 0,
        ];
    }

    /**
     * Scope the store to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }
}
