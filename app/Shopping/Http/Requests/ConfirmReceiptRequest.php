<?php

namespace App\Shopping\Http\Requests;

use App\Shopping\Enums\ShoppingCategory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating receipt review edits and confirmation payloads.
 */
class ConfirmReceiptRequest extends FormRequest
{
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
            'expected_revision' => ['nullable', 'integer', 'min:1'],
            'store_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_stores', 'id')->where('calendar_id', $calendarId),
            ],
            'new_store_name' => ['nullable', 'string', 'max:120'],
            'purchased_at' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'total_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['nullable', 'array', 'max:500'],
            'lines.*.shopping_item_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_items', 'id')->where('calendar_id', $calendarId),
            ],
            'lines.*.create_catalog_item' => ['nullable', 'boolean'],
            'lines.*.catalog_item_name' => ['nullable', 'string', 'max:120'],
            'lines.*.raw_name' => ['required', 'string', 'max:255'],
            'lines.*.normalized_name' => ['nullable', 'string', 'max:255'],
            'lines.*.category' => ['nullable', 'string', Rule::in(ShoppingCategory::values())],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'lines.*.unit' => ['nullable', 'string', 'max:32'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'lines.*.line_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'lines.*.is_ignored' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Reject stale-tab submissions whose calendar_id no longer matches the active household.
     */
    protected function passedValidation(): void
    {
        $calendarId = $this->input('calendar_id');

        if ($calendarId !== null && (int) $calendarId !== $this->attributes->get('shopping_calendar')?->id) {
            abort(404);
        }
    }
}
