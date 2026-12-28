<?php

namespace App\Shopping\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validating snoozing a replenishment suggestion.
 */
class SnoozeSuggestionRequest extends FormRequest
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
        return [
            'calendar_id' => ['nullable', 'integer'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ];
    }
}
