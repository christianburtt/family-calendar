<?php

namespace App\Shopping\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validating one to five uploaded receipt photos or PDFs.
 */
class StoreReceiptRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxKb = ((int) config('shopping.max_upload_mb', 25)) * 1024;
        $maxFiles = (int) config('shopping.max_files_per_receipt', 5);
        $mimeTypes = implode(',', (array) config('shopping.accepted_mime_types', []));

        return [
            'calendar_id' => ['nullable', 'integer'],
            'files' => ['required', 'array', 'min:1', 'max:'.$maxFiles],
            'files.*' => [
                'required',
                'file',
                'max:'.$maxKb,
                'mimetypes:'.$mimeTypes,
            ],
        ];
    }

    /**
     * Explain upload rejections in terms of household receipt files.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'files.*.mimetypes' => __('Receipt files must be a PDF or a photo (JPEG, PNG, HEIC, WEBP).'),
            'files.*.max' => __('Each file must be under :max MB.', ['max' => config('shopping.max_upload_mb', 25)]),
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
