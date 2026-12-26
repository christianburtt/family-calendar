<?php

namespace App\Shopping\Ocr;

use App\Shopping\Models\ReceiptFile;

/**
 * No-op OCR engine for local development and tests without API credentials.
 */
class NullReceiptOcrEngine implements ReceiptOcrEngine
{
    public function extract(ReceiptFile $file): ReceiptOcrResult
    {
        return new ReceiptOcrResult(
            markdown: '',
            model: 'none',
        );
    }
}
