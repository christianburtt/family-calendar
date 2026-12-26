<?php

namespace App\Shopping\Http\Requests;

use App\Shopping\Enums\ShoppingCategory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating updates to a catalog item.
 */
class UpdateCatalogItemRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', Rule::in(ShoppingCategory::values())],
            'preferred_store_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_stores', 'id')->where('calendar_id', $calendarId),
            ],
            'default_quantity' => ['nullable', 'numeric', 'min:0.01', 'max:99999'],
            'default_unit' => ['nullable', 'string', 'max:32'],
            'restock_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
