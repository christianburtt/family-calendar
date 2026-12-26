<?php

namespace App\Shopping\Http\Requests;

use App\Shopping\Enums\ShoppingCategory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating a new entry on the household shopping list.
 */
class StoreListEntryRequest extends FormRequest
{
    /**
     * Abort early if a stale tab submits a mismatched calendar_id.
     */
    protected function prepareForValidation(): void
    {
        $calendarId = $this->attributes->get('shopping_calendar')?->id;
        $submittedCalendarId = $this->input('calendar_id');

        if ($submittedCalendarId !== null && $submittedCalendarId !== '' && (int) $submittedCalendarId !== $calendarId) {
            abort(404);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $calendarId = $this->attributes->get('shopping_calendar')?->id;

        return [
            'calendar_id' => ['nullable', 'integer'],
            'shopping_item_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_items', 'id')->where('calendar_id', $calendarId),
            ],
            'store_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_stores', 'id')->where('calendar_id', $calendarId),
            ],
            'name' => ['required_without:shopping_item_id', 'nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', Rule::in(ShoppingCategory::values())],
            'quantity' => ['nullable', 'numeric', 'min:0.01', 'max:99999'],
            'unit' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:500'],
            'save_to_catalog' => ['nullable', 'boolean'],
        ];
    }
}
