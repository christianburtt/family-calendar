<?php

namespace App\Shopping\Extraction;

/**
 * No-op extractor for local development and tests without API credentials.
 */
class NullReceiptExtractor implements ReceiptExtractor
{
    public function extract(string $markdown): ?ExtractedReceipt
    {
        return null;
    }
}
