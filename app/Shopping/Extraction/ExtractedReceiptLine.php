<?php

namespace App\Shopping\Extraction;

use App\Shopping\Enums\ShoppingCategory;

/**
 * One extracted line item from a supermarket receipt.
 */
final readonly class ExtractedReceiptLine
{
    public function __construct(
        public string $rawName,
        public ?string $normalizedName,
        public ShoppingCategory $category,
        public float $quantity,
        public ?string $unit,
        public ?float $unitPrice,
        public ?float $lineTotal,
        public bool $isIgnored = false,
    ) {}
}
