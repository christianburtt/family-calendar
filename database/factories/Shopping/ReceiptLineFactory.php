<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReceiptLine>
 */
class ReceiptLineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = 1;
        $unitPrice = fake()->randomFloat(2, 2, 45);

        return [
            'calendar_id' => Calendar::factory(),
            'shopping_receipt_id' => Receipt::factory(),
            'shopping_item_id' => null,
            'line_order' => 0,
            'raw_name' => fake()->randomElement(['LAPTE ZUZU 3.5% 1L', 'PAINE NEAGRA 500G', 'OUA FERMA 10BUC', 'ROSII ROMANESTI KG']),
            'normalized_name' => fake()->randomElement(['Lapte 3.5% 1L', 'Pâine neagră', 'Ouă 10 buc', 'Roșii']),
            'category' => fake()->randomElement(ShoppingCategory::cases()),
            'quantity' => $quantity,
            'unit' => 'buc',
            'unit_price' => $unitPrice,
            'line_total' => $unitPrice,
            'is_ignored' => false,
        ];
    }

    /**
     * Scope the receipt line to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }

    /**
     * Attach the line to an existing receipt and its calendar.
     */
    public function forReceipt(Receipt $receipt): static
    {
        return $this->state(fn (): array => [
            'calendar_id' => $receipt->calendar_id,
            'shopping_receipt_id' => $receipt->id,
        ]);
    }
}
