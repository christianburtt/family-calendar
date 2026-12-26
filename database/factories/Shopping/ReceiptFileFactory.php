<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReceiptFile>
 */
class ReceiptFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'receipt-'.fake()->numerify('####').'.jpg';

        return [
            'calendar_id' => Calendar::factory(),
            'shopping_receipt_id' => Receipt::factory(),
            'page_order' => 1,
            'original_name' => $name,
            'disk' => null,
            'path' => 'shopping/'.Str::uuid().'/'.$name,
            'mime_type' => 'image/jpeg',
            'size' => fake()->numberBetween(40_000, 900_000),
            'sha256' => hash('sha256', Str::random(32)),
            'thumbnail_path' => null,
            'ocr_markdown' => null,
        ];
    }

    /**
     * Scope the receipt file to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }

    /**
     * Attach the file to an existing receipt and its calendar.
     */
    public function forReceipt(Receipt $receipt): static
    {
        return $this->state(fn (): array => [
            'calendar_id' => $receipt->calendar_id,
            'shopping_receipt_id' => $receipt->id,
        ]);
    }
}
