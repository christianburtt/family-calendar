<?php

namespace App\Shopping\Http\Requests;

use App\Shopping\Enums\ShoppingCategory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating edits to an existing shopping list entry.
 */
class UpdateListEntryRequest extends FormRequest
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
            'store_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_stores', 'id')->where('calendar_id', $calendarId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'category' => ['sometimes', 'required', 'string', Rule::in(ShoppingCategory::values())],
            'quantity' => ['sometimes', 'required', 'numeric', 'min:0.01', 'max:99999'],
            'unit' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
