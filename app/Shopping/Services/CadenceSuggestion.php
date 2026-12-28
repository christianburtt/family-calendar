<?php

namespace App\Shopping\Services;

/**
 * Computed replenishment cadence and urgency state for a catalog item.
 */
final readonly class CadenceSuggestion
{
    public function __construct(
        public int $shoppingItemId,
        public string $name,
        public string $category,
        public string $categoryLabel,
        public ?int $preferredStoreId,
        public ?string $preferredStoreName,
        public ?string $preferredStoreColor,
        public ?int $recommendedStoreId,
        public ?string $recommendedStoreName,
        public ?string $recommendedStoreColor,
        public ?float $defaultQuantity,
        public ?string $defaultUnit,
        public int $intervalDays,
        public string $intervalSource,
        public string $confidence,
        public int $purchaseCount,
        public ?string $lastPurchasedAt,
        public ?int $daysSincePurchase,
        public ?string $nextDueAt,
        public ?int $daysUntilDue,
        public string $urgency,
        public string $reason,
        public ?float $bestPrice,
        public ?int $bestPriceStoreId,
        public ?string $bestPriceStoreName,
        public ?string $currency,
        public bool $isSnoozed,
        public ?string $snoozedUntil,
        public bool $alreadyOnList,
    ) {}

    /**
     * Convert the suggestion to a JSON-serializable array.
     *
     * @return array{
     *     shopping_item_id: int,
     *     name: string,
     *     category: string,
     *     category_label: string,
     *     preferred_store_id: int|null,
     *     preferred_store_name: string|null,
     *     preferred_store_color: string|null,
     *     recommended_store_id: int|null,
     *     recommended_store_name: string|null,
     *     recommended_store_color: string|null,
     *     default_quantity: float|null,
     *     default_unit: string|null,
     *     interval_days: int,
     *     interval_source: string,
     *     confidence: string,
     *     purchase_count: int,
     *     last_purchased_at: string|null,
     *     days_since_purchase: int|null,
     *     next_due_at: string|null,
     *     days_until_due: int|null,
     *     urgency: string,
     *     reason: string,
     *     best_price: float|null,
     *     best_price_store_id: int|null,
     *     best_price_store_name: string|null,
     *     currency: string|null,
     *     is_snoozed: bool,
     *     snoozed_until: string|null,
     *     already_on_list: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'shopping_item_id' => $this->shoppingItemId,
            'name' => $this->name,
            'category' => $this->category,
            'category_label' => $this->categoryLabel,
            'preferred_store_id' => $this->preferredStoreId,
            'preferred_store_name' => $this->preferredStoreName,
            'preferred_store_color' => $this->preferredStoreColor,
            'recommended_store_id' => $this->recommendedStoreId,
            'recommended_store_name' => $this->recommendedStoreName,
            'recommended_store_color' => $this->recommendedStoreColor,
            'default_quantity' => $this->defaultQuantity,
            'default_unit' => $this->defaultUnit,
            'interval_days' => $this->intervalDays,
            'interval_source' => $this->intervalSource,
            'confidence' => $this->confidence,
            'purchase_count' => $this->purchaseCount,
            'last_purchased_at' => $this->lastPurchasedAt,
            'days_since_purchase' => $this->daysSincePurchase,
            'next_due_at' => $this->nextDueAt,
            'days_until_due' => $this->daysUntilDue,
            'urgency' => $this->urgency,
            'reason' => $this->reason,
            'best_price' => $this->bestPrice,
            'best_price_store_id' => $this->bestPriceStoreId,
            'best_price_store_name' => $this->bestPriceStoreName,
            'currency' => $this->currency,
            'is_snoozed' => $this->isSnoozed,
            'snoozed_until' => $this->snoozedUntil,
            'already_on_list' => $this->alreadyOnList,
        ];
    }
}
