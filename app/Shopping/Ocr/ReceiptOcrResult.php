<?php

namespace App\Shopping\Ocr;

/**
 * Text extracted from a single receipt file.
 */
final readonly class ReceiptOcrResult
{
    public function __construct(
        public string $markdown,
        public ?string $model = null,
    ) {}

    /**
     * Whether OCR produced no readable text.
     */
    public function isEmpty(): bool
    {
        return trim($this->markdown) === '';
    }
}
