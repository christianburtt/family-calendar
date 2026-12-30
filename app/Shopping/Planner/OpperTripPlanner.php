<?php

namespace App\Shopping\Planner;

use App\Support\Opper\OpperClient;
use Throwable;

/**
 * AI-assisted trip planner using Opper JSON-schema completions with deterministic fallback.
 */
class OpperTripPlanner implements TripPlanner
{
    /**
     * @param  array{base_url?: string, api_key?: string|null, model?: string, timeout?: int}  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly RuleBasedTripPlanner $fallback = new RuleBasedTripPlanner,
    ) {}

    /**
     * @return list<PlannedStoreRun>
     */
    public function plan(TripPlanInput $input): array
    {
        $eligibleItems = array_values(array_filter(
            $input->items,
            static fn (array $item): bool => ! $item['already_on_list'],
        ));

        if ($eligibleItems === []) {
            return [];
        }

        try {
            $decoded = OpperClient::fromConfig($this->config)->chatJsonSchema(
                systemPrompt: $this->instructions(),
                userContent: $this->encodeInput($input->stores, $eligibleItems),
                schemaName: 'shopping_trip_plan',
                schema: $this->schema(),
                extraPayload: ['max_tokens' => 4_096],
            );
        } catch (Throwable) {
            return $this->fallback->plan($input);
        }

        if ($decoded === null || ! is_array($decoded['runs'] ?? null)) {
            return $this->fallback->plan($input);
        }

        $runs = $this->mapAndValidate($decoded['runs'], $input->stores, $eligibleItems);

        if ($runs === null) {
            return $this->fallback->plan($input);
        }

        return $runs;
    }

    /**
     * Validate Opper's grouped runs against known stores and eligible items.
     *
     * Returns null when the response is empty or omits any eligible item so the
     * caller can fall back to the deterministic planner.
     *
     * @param  array<int|string, mixed>  $rawRuns
     * @param  list<array{id: int, name: string, color: string|null}>  $stores
     * @param  list<array{
     *     shopping_item_id: int,
     *     name: string,
     *     category: string|null,
     *     preferred_store_id: int|null,
     *     best_price_store_id: int|null,
     *     best_price: float|int|null,
     *     currency: string|null,
     *     urgency: string,
     *     days_until_due: int|null,
     *     default_quantity: float|int|null,
     *     default_unit: string|null,
     *     already_on_list: bool,
     * }>  $eligibleItems
     * @return list<PlannedStoreRun>|null
     */
    private function mapAndValidate(array $rawRuns, array $stores, array $eligibleItems): ?array
    {
        /** @var array<int, array{id: int, name: string, color: string|null}> $storesById */
        $storesById = [];
        foreach ($stores as $store) {
            $storesById[$store['id']] = $store;
        }

        /** @var array<int, array{
         *     shopping_item_id: int,
         *     name: string,
         *     urgency: string,
         * }> $itemsById */
        $itemsById = [];
        foreach ($eligibleItems as $item) {
            $itemsById[$item['shopping_item_id']] = $item;
        }

        /** @var array<int, true> $seenItemIds */
        $seenItemIds = [];
        $runs = [];

        foreach ($rawRuns as $rawRun) {
            if (! is_array($rawRun)) {
                continue;
            }

            $rawStoreId = $rawRun['store_id'] ?? null;
            if ($rawStoreId !== null && ! is_int($rawStoreId)) {
                continue;
            }

            if ($rawStoreId !== null && ! isset($storesById[$rawStoreId])) {
                continue;
            }

            if (! is_array($rawRun['items'] ?? null)) {
                continue;
            }

            $runItems = [];
            $hasOverdue = false;

            foreach ($rawRun['items'] as $rawItem) {
                if (! is_array($rawItem)) {
                    continue;
                }

                $itemId = $rawItem['shopping_item_id'] ?? null;
                if (! is_int($itemId) || ! isset($itemsById[$itemId]) || isset($seenItemIds[$itemId])) {
                    continue;
                }

                $seenItemIds[$itemId] = true;
                $sourceItem = $itemsById[$itemId];

                if ($sourceItem['urgency'] === 'overdue') {
                    $hasOverdue = true;
                }

                $runItems[] = new PlannedRunItem(
                    shoppingItemId: $itemId,
                    name: $sourceItem['name'],
                    note: $this->cleanString($rawItem['note'] ?? null, 120),
                );
            }

            if ($runItems === []) {
                continue;
            }

            $store = $rawStoreId !== null ? $storesById[$rawStoreId] : null;
            $reason = $this->cleanString($rawRun['reason'] ?? null, 160) ?? 'Recommended store run';
            $suggestedDay = $this->cleanString($rawRun['suggested_day'] ?? null, 40)
                ?? ($hasOverdue ? 'Today' : 'Soon');

            $runs[] = new PlannedStoreRun(
                storeId: $store['id'] ?? null,
                storeName: $store['name'] ?? 'Any store',
                storeColor: $store['color'] ?? null,
                reason: $reason,
                suggestedDay: $suggestedDay,
                items: $runItems,
            );
        }

        if ($runs === [] || count($seenItemIds) < count($itemsById)) {
            return null;
        }

        return $runs;
    }

    /**
     * @param  list<array{id: int, name: string, color: string|null}>  $stores
     * @param  list<array<string, mixed>>  $eligibleItems
     */
    private function encodeInput(array $stores, array $eligibleItems): string
    {
        $encoded = json_encode([
            'stores' => $stores,
            'items' => $eligibleItems,
        ], JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '{}';
    }

    private function cleanString(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }

    private function instructions(): string
    {
        return implode("\n", [
            'You are a household grocery trip planner.',
            'Group every provided due item into practical store runs using the provided stores list.',
            'Rules:',
            '- Use only store_id values from the provided stores list, or null when no store fits ("Any store").',
            '- Include every provided shopping_item_id exactly once. Never invent, omit, or duplicate items.',
            '- Prefer each item\'s preferred_store_id when set, otherwise best_price_store_id, while avoiding tiny 1-item trips if consolidating makes sense.',
            '- Set suggested_day to "Today" when any item in the run is overdue, otherwise "Soon" or a short day label.',
            '- Keep reason concise and human-readable (e.g. "Preferred store for 3 items").',
            '- Keep item note short (optional, e.g. best recent price or quantity hint) or null.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'runs' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'store_id' => ['type' => ['integer', 'null']],
                            'reason' => ['type' => 'string', 'maxLength' => 160],
                            'suggested_day' => ['type' => 'string', 'maxLength' => 40],
                            'items' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'shopping_item_id' => ['type' => 'integer'],
                                        'note' => ['type' => ['string', 'null'], 'maxLength' => 120],
                                    ],
                                    'required' => ['shopping_item_id'],
                                ],
                            ],
                        ],
                        'required' => ['store_id', 'reason', 'suggested_day', 'items'],
                    ],
                ],
            ],
            'required' => ['runs'],
        ];
    }
}
