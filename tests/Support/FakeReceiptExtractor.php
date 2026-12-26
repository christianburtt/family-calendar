<?php

namespace Tests\Support;

use App\Shopping\Extraction\ExtractedReceipt;
use App\Shopping\Extraction\ReceiptExtractor;
use RuntimeException;

/**
 * Fake structured receipt extractor for tests.
 */
class FakeReceiptExtractor implements ReceiptExtractor
{
    private ?ExtractedReceipt $result = null;

    private bool $shouldThrow = false;

    public int $calls = 0;

    public ?string $lastMarkdown = null;

    /**
     * Configure the structured receipt to return.
     */
    public function willReturn(?ExtractedReceipt $receipt): static
    {
        $this->result = $receipt;

        return $this;
    }

    /**
     * Simulate an unexpected extractor exception.
     */
    public function willThrow(): static
    {
        $this->shouldThrow = true;

        return $this;
    }

    public function extract(string $markdown): ?ExtractedReceipt
    {
        $this->calls++;
        $this->lastMarkdown = $markdown;

        if ($this->shouldThrow) {
            throw new RuntimeException('Extractor failed.');
        }

        return $this->result;
    }
}
