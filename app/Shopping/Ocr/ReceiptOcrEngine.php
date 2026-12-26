<?php

namespace App\Shopping\Ocr;

use App\Shopping\Models\ReceiptFile;

/**
 * Reads the text out of a stored receipt file.
 */
interface ReceiptOcrEngine
{
    /**
     * Extract text from a single receipt file.
     *
     * @throws ReceiptOcrException when the engine cannot read the file
     */
    public function extract(ReceiptFile $file): ReceiptOcrResult;
}
