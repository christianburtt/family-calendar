<?php

namespace App\Shopping\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating a new store for the household.
 */
class StoreStoreRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'color' => ['required', 'string', Rule::in(self::palette())],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    /**
     * The colours a store may use, matching the family palette.
     *
     * @return list<string>
     */
    public static function palette(): array
    {
        return [
            '#dc2626', '#ea580c', '#d97706', '#16a34a', '#0d9488',
            '#0284c7', '#2563eb', '#7c3aed', '#c026d3', '#db2777',
        ];
    }
}
