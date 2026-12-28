<?php

namespace App\Shopping\Services;

use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Support\TextFolding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Confirms (or updates an already-confirmed) shopping receipt transactionally.
 *
 * Persists store/item edits, creates inline stores or catalog items when
 * requested, learns receipt aliases for future auto-matching, and atomically
 * auto-checks off matching active shopping list entries on initial confirmation.
 */
final class ConfirmShoppingReceipt
{
    private const string DEFAULT_STORE_COLOR = '#2563eb';

    /**
     * Confirm or update a receipt and return the count of newly checked list entries.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Receipt $receipt, User $user, array $payload): int
    {
        return Cache::lock('shopping:calendar:'.$receipt->calendar_id.':catalog', 10)
            ->block(5, function () use ($receipt, $user, $payload): int {
                return DB::transaction(function () use ($receipt, $user, $payload): int {
                    /** @var Receipt $locked */
                    $locked = Receipt::query()->lockForUpdate()->findOrFail($receipt->id);

                    if (isset($payload['expected_revision']) && (int) $payload['expected_revision'] !== (int) $locked->revision) {
                        throw ValidationException::withMessages([
                            'expected_revision' => __('This receipt was updated by someone else. Please reload and try again.'),
                        ]);
                    }

                    $wasConfirmed = $locked->status === ReceiptStatus::Confirmed;

                    $storeId = $this->resolveStoreId($locked, $payload);

                    if (array_key_exists('lines', $payload)) {
                        /** @var list<array<string, mixed>> $linePayloads */
                        $linePayloads = is_array($payload['lines']) ? array_values($payload['lines']) : [];
                        $savedLines = $this->syncLines($locked, $user, $storeId, $linePayloads);
                    } else {
                        $savedLines = $this->existingLines($locked);
                    }

                    $currency = strtoupper(trim((string) ($payload['currency'] ?? $locked->currency ?? config('shopping.default_currency', 'RON'))));

                    $attributes = [
                        'store_id' => $storeId,
                        'purchased_at' => array_key_exists('purchased_at', $payload) ? $payload['purchased_at'] : $locked->purchased_at,
                        'currency' => $currency !== '' ? $currency : 'RON',
                        'total_amount' => array_key_exists('total_amount', $payload) ? $payload['total_amount'] : $locked->total_amount,
                        'notes' => array_key_exists('notes', $payload) ? $payload['notes'] : $locked->notes,
                        'revision' => ((int) $locked->revision) + 1,
                    ];

                    if (! $wasConfirmed) {
                        $attributes['status'] = ReceiptStatus::Confirmed;
                        $attributes['confirmed_by_id'] = $user->id;
                        $attributes['confirmed_at'] = now();
                    }

                    $locked->forceFill($attributes)->save();

                    $this->clearSnoozedItems($locked, $savedLines);

                    if ($wasConfirmed) {
                        return 0;
                    }

                    return $this->autoCheckListEntries($locked, $user, $savedLines);
                });
            });
    }

    /**
     * Resolve or inline-create the household store for this receipt.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveStoreId(Receipt $receipt, array $payload): ?int
    {
        $newStoreName = is_string($payload['new_store_name'] ?? null)
            ? trim($payload['new_store_name'])
            : '';

        if ($newStoreName !== '') {
            $foldedNew = TextFolding::fold($newStoreName);

            $existing = Store::query()
                ->inCalendar($receipt->calendar_id)
                ->get()
                ->first(fn (Store $store): bool => TextFolding::fold($store->name) === $foldedNew);

            if ($existing !== null) {
                return $existing->id;
            }

            $store = Store::create([
                'calendar_id' => $receipt->calendar_id,
                'name' => $newStoreName,
                'color' => self::DEFAULT_STORE_COLOR,
                'sort_order' => 0,
            ]);

            return $store->id;
        }

        if (! array_key_exists('store_id', $payload)) {
            return $receipt->store_id;
        }

        $storeId = $payload['store_id'];

        if ($storeId === null) {
            return null;
        }

        return Store::query()
            ->inCalendar($receipt->calendar_id)
            ->findOrFail((int) $storeId)
            ->id;
    }

    /**
     * Replace receipt lines, create inline catalog items, and upsert aliases.
     *
     * @param  list<array<string, mixed>>  $linePayloads
     * @return list<array{shopping_item_id: int|null, raw_name: string, normalized_name: string|null, is_ignored: bool}>
     */
    private function syncLines(Receipt $receipt, User $user, ?int $storeId, array $linePayloads): array
    {
        $receipt->lines()->delete();

        $saved = [];

        foreach ($linePayloads as $index => $line) {
            $rawName = trim((string) ($line['raw_name'] ?? ''));

            if ($rawName === '') {
                continue;
            }

            $normalizedName = is_string($line['normalized_name'] ?? null) && trim($line['normalized_name']) !== ''
                ? trim($line['normalized_name'])
                : null;

            $categoryInput = $line['category'] ?? ShoppingCategory::Other->value;
            $category = $categoryInput instanceof ShoppingCategory
                ? $categoryInput
                : (is_string($categoryInput) ? (ShoppingCategory::tryFrom($categoryInput) ?? ShoppingCategory::Other) : ShoppingCategory::Other);

            $quantity = is_numeric($line['quantity'] ?? null) && (float) $line['quantity'] > 0
                ? round((float) $line['quantity'], 3)
                : 1.0;

            $unit = is_string($line['unit'] ?? null) && trim($line['unit']) !== ''
                ? mb_substr(trim($line['unit']), 0, 32)
                : null;

            $unitPrice = is_numeric($line['unit_price'] ?? null)
                ? round((float) $line['unit_price'], 2)
                : null;

            $lineTotal = is_numeric($line['line_total'] ?? null)
                ? round((float) $line['line_total'], 2)
                : null;

            $isIgnored = (bool) ($line['is_ignored'] ?? false);

            $shoppingItemId = $this->resolveLineItemId(
                receipt: $receipt,
                user: $user,
                storeId: $storeId,
                line: $line,
                rawName: $rawName,
                normalizedName: $normalizedName,
                category: $category,
                unit: $unit,
                isIgnored: $isIgnored,
            );

            $receipt->lines()->create([
                'calendar_id' => $receipt->calendar_id,
                'shopping_item_id' => $shoppingItemId,
                'line_order' => $index + 1,
                'raw_name' => $rawName,
                'normalized_name' => $normalizedName,
                'category' => $category,
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'is_ignored' => $isIgnored,
            ]);

            if (! $isIgnored && $shoppingItemId !== null) {
                $this->upsertAlias($receipt->calendar_id, $shoppingItemId, $rawName);
            }

            $saved[] = [
                'shopping_item_id' => $shoppingItemId,
                'raw_name' => $rawName,
                'normalized_name' => $normalizedName,
                'is_ignored' => $isIgnored,
            ];
        }

        return $saved;
    }

    /**
     * Preserve existing receipt lines and upsert aliases for any matched non-ignored lines.
     *
     * @return list<array{shopping_item_id: int|null, raw_name: string, normalized_name: string|null, is_ignored: bool}>
     */
    private function existingLines(Receipt $receipt): array
    {
        $saved = [];

        foreach ($receipt->lines()->get() as $line) {
            /** @var ReceiptLine $line */
            if (! $line->is_ignored && $line->shopping_item_id !== null) {
                $this->upsertAlias($receipt->calendar_id, $line->shopping_item_id, $line->raw_name);
            }

            $saved[] = [
                'shopping_item_id' => $line->shopping_item_id,
                'raw_name' => $line->raw_name,
                'normalized_name' => $line->normalized_name,
                'is_ignored' => $line->is_ignored,
            ];
        }

        return $saved;
    }

    /**
     * Resolve an existing catalog item or create a new one inline when requested.
     *
     * @param  array<string, mixed>  $line
     */
    private function resolveLineItemId(
        Receipt $receipt,
        User $user,
        ?int $storeId,
        array $line,
        string $rawName,
        ?string $normalizedName,
        ShoppingCategory $category,
        ?string $unit,
        bool $isIgnored,
    ): ?int {
        if (isset($line['shopping_item_id']) && $line['shopping_item_id'] !== '') {
            return ShoppingItem::query()
                ->inCalendar($receipt->calendar_id)
                ->findOrFail((int) $line['shopping_item_id'])
                ->id;
        }

        if ($isIgnored || ! (bool) ($line['create_catalog_item'] ?? false)) {
            return null;
        }

        $itemName = is_string($line['catalog_item_name'] ?? null) && trim($line['catalog_item_name']) !== ''
            ? trim($line['catalog_item_name'])
            : ($normalizedName ?? $rawName);

        $foldedItemName = TextFolding::fold($itemName);

        if ($foldedItemName === '') {
            return null;
        }

        $existing = ShoppingItem::query()
            ->inCalendar($receipt->calendar_id)
            ->get()
            ->first(fn (ShoppingItem $item): bool => TextFolding::fold($item->name) === $foldedItemName);

        if ($existing !== null) {
            return $existing->id;
        }

        $created = ShoppingItem::create([
            'calendar_id' => $receipt->calendar_id,
            'preferred_store_id' => $storeId,
            'name' => $itemName,
            'category' => $category,
            'default_unit' => $unit,
            'created_by_id' => $user->id,
        ]);

        return $created->id;
    }

    /**
     * Persist or update a household alias from a receipt label to a catalog item.
     */
    private function upsertAlias(int $calendarId, int $shoppingItemId, string $rawText): void
    {
        $folded = TextFolding::fold($rawText);

        if ($folded === '') {
            return;
        }

        ItemAlias::query()->updateOrCreate(
            [
                'calendar_id' => $calendarId,
                'folded_text' => $folded,
            ],
            [
                'shopping_item_id' => $shoppingItemId,
                'raw_text' => $rawText,
            ],
        );
    }

    /**
     * Atomically check off matching unchecked shopping list entries.
     *
     * Matches by `shopping_item_id` first, then falls back to exact folded name
     * matching for ad-hoc list entries (`shopping_item_id = null`).
     *
     * @param  list<array{shopping_item_id: int|null, raw_name: string, normalized_name: string|null, is_ignored: bool}>  $savedLines
     */
    private function autoCheckListEntries(Receipt $receipt, User $user, array $savedLines): int
    {
        $matchedItemIds = [];
        $foldedNames = [];

        foreach ($savedLines as $line) {
            if ($line['is_ignored']) {
                continue;
            }

            if ($line['shopping_item_id'] !== null) {
                $matchedItemIds[] = $line['shopping_item_id'];
            }

            $foldedNormalized = TextFolding::fold($line['normalized_name']);
            if ($foldedNormalized !== '') {
                $foldedNames[$foldedNormalized] = true;
            }

            $foldedRaw = TextFolding::fold($line['raw_name']);
            if ($foldedRaw !== '') {
                $foldedNames[$foldedRaw] = true;
            }
        }

        $matchedItemIds = array_values(array_unique($matchedItemIds));
        $now = now();
        $checkedCount = 0;

        if ($matchedItemIds !== []) {
            $checkedCount += ShoppingListEntry::query()
                ->inCalendar($receipt->calendar_id)
                ->where('is_checked', false)
                ->whereIn('shopping_item_id', $matchedItemIds)
                ->update([
                    'is_checked' => true,
                    'checked_at' => $now,
                    'checked_by_id' => $user->id,
                ]);
        }

        if ($foldedNames !== []) {
            $adHocIds = ShoppingListEntry::query()
                ->inCalendar($receipt->calendar_id)
                ->where('is_checked', false)
                ->whereNull('shopping_item_id')
                ->get(['id', 'name'])
                ->filter(fn (ShoppingListEntry $entry): bool => isset($foldedNames[TextFolding::fold($entry->name)]))
                ->pluck('id')
                ->all();

            if ($adHocIds !== []) {
                $checkedCount += ShoppingListEntry::query()
                    ->inCalendar($receipt->calendar_id)
                    ->where('is_checked', false)
                    ->whereNull('shopping_item_id')
                    ->whereIn('id', $adHocIds)
                    ->update([
                        'is_checked' => true,
                        'checked_at' => $now,
                        'checked_by_id' => $user->id,
                    ]);
            }
        }

        return $checkedCount;
    }

    /**
     * Clear snooze timestamps on catalog items purchased on this receipt.
     *
     * @param  list<array{shopping_item_id: int|null, raw_name: string, normalized_name: string|null, is_ignored: bool}>  $savedLines
     */
    private function clearSnoozedItems(Receipt $receipt, array $savedLines): void
    {
        $itemIds = [];

        foreach ($savedLines as $line) {
            if (! $line['is_ignored'] && $line['shopping_item_id'] !== null) {
                $itemIds[] = $line['shopping_item_id'];
            }
        }

        $itemIds = array_values(array_unique($itemIds));

        if ($itemIds === []) {
            return;
        }

        ShoppingItem::query()
            ->inCalendar($receipt->calendar_id)
            ->whereNotNull('snoozed_until')
            ->whereIn('id', $itemIds)
            ->update(['snoozed_until' => null]);
    }
}
