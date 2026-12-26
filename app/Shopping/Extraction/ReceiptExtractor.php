<?php

namespace App\Shopping\Extraction;

/**
 * Parses raw OCR markdown into a structured receipt with line items.
 */
interface ReceiptExtractor
{
    /**
     * Extract structured receipt fields and lines from OCR markdown.
     */
    public function extract(string $markdown): ?ExtractedReceipt;
}
