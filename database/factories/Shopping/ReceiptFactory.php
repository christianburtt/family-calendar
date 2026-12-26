<?php

namespace Database\Factories\Shopping;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Models\Receipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Receipt>
 */
class ReceiptFactory extends Factory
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
            'store_id' => null,
            'store_name_raw' => fake()->randomElement(['KAUFLAND ROMANIA', 'LIDL DISCOUNT', 'MEGA IMAGE', 'CARREFOUR']),
            'purchased_at' => fake()->dateTimeBetween('-3 months')->format('Y-m-d'),
            'currency' => 'RON',
            'total_amount' => fake()->randomFloat(2, 15, 450),
            'status' => ReceiptStatus::Review,
            'ocr_text' => null,
            'ocr_error' => null,
            'ocr_model' => null,
            'extractor_model' => null,
            'uploaded_by_id' => User::factory(),
            'confirmed_by_id' => null,
            'confirmed_at' => null,
            'duplicate_of_id' => null,
            'notes' => null,
        ];
    }

    /**
     * Scope the receipt to the given calendar.
     */
    public function onCalendar(Calendar $calendar): static
    {
        return $this->state(fn (): array => ['calendar_id' => $calendar->id]);
    }

    /**
     * Mark the receipt as waiting in the OCR queue.
     */
    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => ReceiptStatus::Pending]);
    }

    /**
     * Mark the receipt as currently being processed.
     */
    public function processing(): static
    {
        return $this->state(fn (): array => ['status' => ReceiptStatus::Processing]);
    }

    /**
     * Mark the receipt as ready for human review.
     */
    public function review(): static
    {
        return $this->state(fn (): array => ['status' => ReceiptStatus::Review]);
    }

    /**
     * Mark the receipt as confirmed by a household member.
     */
    public function confirmed(): static
    {
        return $this->state(fn (): array => [
            'status' => ReceiptStatus::Confirmed,
            'confirmed_by_id' => User::factory(),
            'confirmed_at' => now(),
        ]);
    }

    /**
     * Mark OCR or extraction as having failed.
     */
    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => ReceiptStatus::Failed,
            'ocr_error' => 'Receipt OCR failed.',
        ]);
    }
}
