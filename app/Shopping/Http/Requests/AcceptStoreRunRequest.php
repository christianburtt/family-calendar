<?php

namespace App\Shopping\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating bulk acceptance of replenishment suggestions or a planned store run.
 */
class AcceptStoreRunRequest extends FormRequest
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
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('shopping_items', 'id')->where('calendar_id', $calendarId),
            ],
            'store_id' => [
                'nullable',
                'integer',
                Rule::exists('shopping_stores', 'id')->where('calendar_id', $calendarId),
            ],
        ];
    }
}
