<?php

namespace App\Shopping\Extraction;

/**
 * Structured receipt header and line items produced by an extractor.
 */
final readonly class ExtractedReceipt
{
    /**
     * @param  list<ExtractedReceiptLine>  $lines
     */
    public function __construct(
        public ?string $storeName,
        public ?string $purchasedAt,
        public string $currency,
        public ?float $totalAmount,
        public array $lines,
        public ?string $model = null,
    ) {}

    /**
     * Whether extraction produced at least one usable field or line item.
     */
    public function isMeaningful(): bool
    {
        return $this->storeName !== null
            || $this->purchasedAt !== null
            || $this->totalAmount !== null
            || $this->lines !== [];
    }
}
