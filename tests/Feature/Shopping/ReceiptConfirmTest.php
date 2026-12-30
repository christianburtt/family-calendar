<?php

use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Services\ConfirmShoppingReceipt;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

test('confirming a receipt creates inline store and catalog items, upserts aliases, and auto-checks list entries atomically', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $calendar = calendarFor($owner, $otherUser);
    $otherCalendar = calendarFor($owner);

    $existingItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Lapte',
        'category' => ShoppingCategory::Dairy,
    ]);

    $uncheckedLinked = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $existingItem->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    $alreadyCheckedLinked = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $existingItem->id,
        'name' => 'Lapte',
        'is_checked' => true,
        'checked_by_id' => $otherUser->id,
        'checked_at' => now()->subHour(),
    ]);
    $alreadyCheckedAt = $alreadyCheckedLinked->checked_at;

    $uncheckedAdHoc = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Pâine integrală',
        'is_checked' => false,
    ]);

    $otherCalendarEntry = ShoppingListEntry::factory()->onCalendar($otherCalendar)->create([
        'shopping_item_id' => null,
        'name' => 'Pâine integrală',
        'is_checked' => false,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'store_id' => null,
        'currency' => 'RON',
    ]);

    $checkedCount = app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'new_store_name' => 'Lidl',
        'purchased_at' => '2026-12-21',
        'currency' => 'RON',
        'total_amount' => 25.49,
        'lines' => [
            [
                'shopping_item_id' => $existingItem->id,
                'raw_name' => 'LAPTE ZUZU 1L',
                'normalized_name' => 'Lapte Zuzu 1L',
                'category' => ShoppingCategory::Dairy->value,
                'quantity' => 1,
                'unit' => 'l',
                'unit_price' => 8.99,
                'line_total' => 8.99,
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => null,
                'create_catalog_item' => true,
                'catalog_item_name' => 'Pâine integrală',
                'raw_name' => 'PAINE INTEGRALA 500G',
                'normalized_name' => 'Pâine integrală',
                'category' => ShoppingCategory::Bakery->value,
                'quantity' => 1,
                'unit' => 'buc',
                'unit_price' => 6.50,
                'line_total' => 6.50,
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => null,
                'raw_name' => 'GARANTIE SGR',
                'normalized_name' => 'Garanție SGR',
                'category' => ShoppingCategory::Other->value,
                'quantity' => 1,
                'unit' => 'buc',
                'unit_price' => 0.50,
                'line_total' => 0.50,
                'is_ignored' => true,
            ],
        ],
    ]);

    $fresh = $receipt->fresh(['store', 'lines']);
    $newCatalogItem = ShoppingItem::query()->inCalendar($calendar)->where('name', 'Pâine integrală')->first();

    expect($checkedCount)->toBe(2)
        ->and($fresh->status)->toBe(ReceiptStatus::Confirmed)
        ->and($fresh->confirmed_by_id)->toBe($owner->id)
        ->and($fresh->confirmed_at)->not->toBeNull()
        ->and($fresh->store)->not->toBeNull()
        ->and($fresh->store->name)->toBe('Lidl')
        ->and($newCatalogItem)->not->toBeNull()
        ->and($fresh->lines)->toHaveCount(3)
        ->and($fresh->lines[1]->shopping_item_id)->toBe($newCatalogItem->id);

    // Aliases created for non-ignored matched lines, not for ignored SGR line.
    expect(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'lapte zuzu 1l')->value('shopping_item_id'))
        ->toBe($existingItem->id)
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'paine integrala 500g')->value('shopping_item_id'))
        ->toBe($newCatalogItem->id)
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'garantie sgr')->exists())
        ->toBeFalse();

    // Unchecked entries were checked off; already-checked entry kept its attribution; other calendar untouched.
    expect($uncheckedLinked->fresh()->is_checked)->toBeTrue()
        ->and($uncheckedLinked->fresh()->checked_by_id)->toBe($owner->id)
        ->and($uncheckedLinked->fresh()->checked_at)->not->toBeNull()
        ->and($uncheckedAdHoc->fresh()->is_checked)->toBeTrue()
        ->and($alreadyCheckedLinked->fresh()->checked_by_id)->toBe($otherUser->id)
        ->and($alreadyCheckedLinked->fresh()->checked_at->equalTo($alreadyCheckedAt))->toBeTrue()
        ->and($otherCalendarEntry->fresh()->is_checked)->toBeFalse();
});

test('editing an already-confirmed receipt updates lines and aliases without re-triggering auto-checkoff', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);

    $receipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $store->id,
        'total_amount' => 20.00,
    ]);

    // Add a new unchecked list entry after initial confirmation.
    $newListEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Cafea',
        'is_checked' => false,
    ]);

    $checkedCount = app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'store_id' => $store->id,
        'purchased_at' => '2026-12-22',
        'currency' => 'RON',
        'total_amount' => 32.00,
        'lines' => [
            [
                'shopping_item_id' => $item->id,
                'raw_name' => 'CAFEA JACOBS 500G',
                'normalized_name' => 'Cafea Jacobs 500g',
                'category' => ShoppingCategory::Pantry->value,
                'quantity' => 1,
                'unit' => 'buc',
                'unit_price' => 32.00,
                'line_total' => 32.00,
                'is_ignored' => false,
            ],
        ],
    ]);

    expect($checkedCount)->toBe(0)
        ->and((float) $receipt->fresh()->total_amount)->toBe(32.00)
        ->and($newListEntry->fresh()->is_checked)->toBeFalse()
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'cafea jacobs 500g')->exists())->toBeTrue();
});

test('confirming a receipt rejects stores or catalog items from another calendar', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $otherStore = Store::factory()->onCalendar($otherCalendar)->create();
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create();
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    expect(fn () => app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'store_id' => $otherStore->id,
        'lines' => [],
    ]))->toThrow(ModelNotFoundException::class);

    expect(fn () => app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'store_id' => null,
        'lines' => [[
            'shopping_item_id' => $otherItem->id,
            'raw_name' => 'CAFEA',
            'normalized_name' => 'Cafea',
            'category' => ShoppingCategory::Pantry->value,
            'quantity' => 1,
            'unit' => 'buc',
            'is_ignored' => false,
        ]],
    ]))->toThrow(ModelNotFoundException::class);
});

test('re-confirming an already confirmed receipt is idempotent and does not re-trigger auto-checkoff', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $entry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create(['store_id' => null]);

    $service = app(ConfirmShoppingReceipt::class);
    $payload = [
        'new_store_name' => 'Lidl',
        'currency' => 'RON',
        'total_amount' => 10.00,
        'lines' => [[
            'shopping_item_id' => $item->id,
            'raw_name' => 'LAPTE 1L',
            'normalized_name' => 'Lapte',
            'category' => ShoppingCategory::Dairy->value,
            'quantity' => 1,
            'unit' => 'l',
            'unit_price' => 10.00,
            'line_total' => 10.00,
            'is_ignored' => false,
        ]],
    ];

    expect($service->handle($receipt, $owner, $payload))->toBe(1);

    $firstConfirm = $receipt->fresh();
    $confirmedAt = $firstConfirm->confirmed_at;
    $confirmedBy = $firstConfirm->confirmed_by_id;
    $checkedAt = $entry->fresh()->checked_at;
    $lineCountBefore = $firstConfirm->lines()->count();

    $lateEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    $payload['total_amount'] = 12.00;

    expect($service->handle($receipt, $owner, $payload))->toBe(0);

    $secondConfirm = $receipt->fresh();

    expect($secondConfirm->status)->toBe(ReceiptStatus::Confirmed)
        ->and($secondConfirm->confirmed_by_id)->toBe($confirmedBy)
        ->and($secondConfirm->confirmed_at->equalTo($confirmedAt))->toBeTrue()
        ->and((float) $secondConfirm->total_amount)->toBe(12.00)
        ->and($secondConfirm->lines()->count())->toBe($lineCountBefore)
        ->and($entry->fresh()->checked_at->equalTo($checkedAt))->toBeTrue()
        ->and($entry->fresh()->checked_by_id)->toBe($owner->id)
        ->and($lateEntry->fresh()->is_checked)->toBeFalse();
});

test('confirming a receipt creates inline store and catalog item inside the receipt calendar only', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $otherStore = Store::factory()->onCalendar($otherCalendar)->create(['name' => 'Lidl']);
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Pâine integrală']);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create(['store_id' => null]);

    $checked = app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'new_store_name' => 'Lidl',
        'lines' => [[
            'shopping_item_id' => null,
            'create_catalog_item' => true,
            'catalog_item_name' => 'Pâine integrală',
            'raw_name' => 'PAINE INTEGRALA',
            'normalized_name' => 'Pâine integrală',
            'category' => ShoppingCategory::Bakery->value,
            'quantity' => 1,
            'unit' => 'buc',
            'unit_price' => 6.50,
            'line_total' => 6.50,
            'is_ignored' => false,
        ]],
    ]);

    $fresh = $receipt->fresh(['store', 'lines']);
    $createdItem = ShoppingItem::query()->inCalendar($calendar)->where('name', 'Pâine integrală')->first();
    $alias = ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'paine integrala')->first();

    expect($checked)->toBe(0)
        ->and($fresh->store)->not->toBeNull()
        ->and($fresh->store->id)->not->toBe($otherStore->id)
        ->and($fresh->store->calendar_id)->toBe($calendar->id)
        ->and($fresh->store->name)->toBe('Lidl')
        ->and($createdItem)->not->toBeNull()
        ->and($createdItem->id)->not->toBe($otherItem->id)
        ->and($createdItem->calendar_id)->toBe($calendar->id)
        ->and($fresh->lines[0]->shopping_item_id)->toBe($createdItem->id)
        ->and($alias)->not->toBeNull()
        ->and($alias->shopping_item_id)->toBe($createdItem->id)
        ->and(Store::query()->inCalendar($otherCalendar)->count())->toBe(1)
        ->and(ShoppingItem::query()->inCalendar($otherCalendar)->count())->toBe(1)
        ->and(ItemAlias::query()->inCalendar($otherCalendar)->exists())->toBeFalse();
});

test('confirming a receipt reuses an existing store and catalog item matched by folded name', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Pâine integrală']);
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create(['store_id' => null]);

    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'new_store_name' => 'LIDL',
        'lines' => [[
            'shopping_item_id' => null,
            'create_catalog_item' => true,
            'catalog_item_name' => 'PAINE INTEGRALA',
            'raw_name' => 'PAINE INTEGRALA 500G',
            'normalized_name' => 'Pâine integrală',
            'category' => ShoppingCategory::Bakery->value,
            'quantity' => 1,
            'unit' => 'buc',
            'is_ignored' => false,
        ]],
    ]);

    expect($receipt->fresh()->store_id)->toBe($store->id)
        ->and($receipt->lines()->first()->shopping_item_id)->toBe($item->id)
        ->and(Store::query()->inCalendar($calendar)->count())->toBe(1)
        ->and(ShoppingItem::query()->inCalendar($calendar)->count())->toBe(1);
});

test('confirming a receipt rolls back inline creation and line changes when a line references another calendar item', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Cafea']);
    $existingItem = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'store_id' => null,
        'currency' => 'RON',
        'total_amount' => 15.00,
    ]);
    $oldLine = ReceiptLine::factory()->forReceipt($receipt)->create([
        'raw_name' => 'OLD LINE',
        'shopping_item_id' => $existingItem->id,
    ]);
    $listEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $existingItem->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    expect(fn () => app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'new_store_name' => 'New Store',
        'currency' => 'RON',
        'total_amount' => 30.00,
        'lines' => [
            [
                'shopping_item_id' => null,
                'create_catalog_item' => true,
                'catalog_item_name' => 'Untracked Item',
                'raw_name' => 'UNTRACKED',
                'normalized_name' => 'Untracked Item',
                'category' => ShoppingCategory::Other->value,
                'quantity' => 1,
                'unit' => 'buc',
                'unit_price' => 10.00,
                'line_total' => 10.00,
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => $otherItem->id,
                'raw_name' => 'CAFEA',
                'normalized_name' => 'Cafea',
                'category' => ShoppingCategory::Pantry->value,
                'quantity' => 1,
                'unit' => 'buc',
                'unit_price' => 20.00,
                'line_total' => 20.00,
                'is_ignored' => false,
            ],
        ],
    ]))->toThrow(ModelNotFoundException::class);

    $fresh = $receipt->fresh(['lines']);

    expect($fresh->status)->toBe(ReceiptStatus::Review)
        ->and((float) $fresh->total_amount)->toBe(15.00)
        ->and($fresh->store_id)->toBeNull()
        ->and($fresh->lines)->toHaveCount(1)
        ->and($fresh->lines[0]->id)->toBe($oldLine->id)
        ->and($fresh->lines[0]->raw_name)->toBe('OLD LINE')
        ->and(Store::query()->inCalendar($calendar)->where('name', 'New Store')->exists())->toBeFalse()
        ->and(ShoppingItem::query()->inCalendar($calendar)->where('name', 'Untracked Item')->exists())->toBeFalse()
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'untracked')->exists())->toBeFalse()
        ->and($listEntry->fresh()->is_checked)->toBeFalse();
});

test('confirming a receipt checks off ad-hoc entries only on exact folded name and skips ignored lines', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);

    $matching = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Pâine integrală',
        'is_checked' => false,
    ]);
    $partial = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Paine',
        'is_checked' => false,
    ]);
    $ignoredMatch = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Garanție SGR',
        'is_checked' => false,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    $checked = app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [
            [
                'shopping_item_id' => null,
                'raw_name' => 'PAINE INTEGRALA 500G',
                'normalized_name' => 'Pâine integrală',
                'category' => ShoppingCategory::Bakery->value,
                'quantity' => 1,
                'unit' => 'buc',
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => null,
                'create_catalog_item' => true,
                'catalog_item_name' => 'Garanție SGR',
                'raw_name' => 'GARANTIE SGR',
                'normalized_name' => 'Garanție SGR',
                'category' => ShoppingCategory::Other->value,
                'quantity' => 1,
                'unit' => 'buc',
                'is_ignored' => true,
            ],
        ],
    ]);

    expect($checked)->toBe(1)
        ->and($matching->fresh()->is_checked)->toBeTrue()
        ->and($matching->fresh()->checked_by_id)->toBe($owner->id)
        ->and($partial->fresh()->is_checked)->toBeFalse()
        ->and($ignoredMatch->fresh()->is_checked)->toBeFalse()
        ->and(ShoppingItem::query()->inCalendar($calendar)->where('name', 'Garanție SGR')->exists())->toBeFalse()
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'garantie sgr')->exists())->toBeFalse();
});

test('confirming a receipt updates an existing alias when an item is remapped and ignores ignored lines', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $firstItem = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $secondItem = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte Zuzu']);
    $ignoredItem = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Garanție']);

    ItemAlias::factory()->onCalendar($calendar)->forItem($firstItem)->create(['raw_text' => 'LAPTE ZUZU 1L']);
    ItemAlias::factory()->onCalendar($calendar)->forItem($firstItem)->create(['raw_text' => 'GARANTIE SGR']);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [
            [
                'shopping_item_id' => $secondItem->id,
                'raw_name' => 'lapte zuzu 1l',
                'normalized_name' => 'Lapte Zuzu 1L',
                'category' => ShoppingCategory::Dairy->value,
                'quantity' => 1,
                'unit' => 'l',
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => $ignoredItem->id,
                'raw_name' => 'GARANTIE SGR',
                'normalized_name' => 'Garanție SGR',
                'category' => ShoppingCategory::Other->value,
                'quantity' => 1,
                'unit' => 'buc',
                'is_ignored' => true,
            ],
        ],
    ]);

    $remapped = ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'lapte zuzu 1l')->get();
    $ignoredAlias = ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'garantie sgr')->first();
    $ignoredLine = $receipt->fresh('lines')->lines->firstWhere('is_ignored', true);

    expect($remapped)->toHaveCount(1)
        ->and($remapped[0]->shopping_item_id)->toBe($secondItem->id)
        ->and($remapped[0]->raw_text)->toBe('lapte zuzu 1l')
        ->and($ignoredAlias?->shopping_item_id)->toBe($firstItem->id)
        ->and($ignoredLine?->shopping_item_id)->toBe($ignoredItem->id);
});

test('confirming a receipt without lines preserves existing lines and defaults missing category to other', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Unt']);

    $listEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Unt',
        'is_checked' => false,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'purchased_at' => '2026-12-20',
    ]);
    $receipt->lines()->create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $item->id,
        'line_order' => 1,
        'raw_name' => 'UNT PRESIDENT',
        'category' => ShoppingCategory::Dairy,
        'quantity' => 1,
        'is_ignored' => false,
    ]);

    // Confirm without sending 'lines' at all -> existing lines preserved, aliases + auto-checkoff still run.
    $checked = app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'total_amount' => 14.50,
    ]);

    expect($checked)->toBe(1)
        ->and($receipt->fresh('lines')->lines)->toHaveCount(1)
        ->and($listEntry->fresh()->is_checked)->toBeTrue()
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'unt president')->exists())->toBeTrue();

    // Update with a line whose category is null/omitted -> defaults safely to Other.
    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [
            [
                'raw_name' => 'PRODUS NECUNOSCUT',
                'category' => null,
                'quantity' => 1,
                'is_ignored' => false,
            ],
        ],
    ]);

    expect($receipt->fresh('lines')->lines[0]->category)->toBe(ShoppingCategory::Other);
});

test('confirming a receipt with a stale expected_revision throws a validation error without overwriting lines', function () {
    $owner = User::factory()->create();
    $secondEditor = User::factory()->create();
    $calendar = calendarFor($owner, $secondEditor);
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();
    $initialRevision = (int) ($receipt->revision ?? 1);

    // First editor submits lines-only edit with initial revision -> succeeds and increments revision.
    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'expected_revision' => $initialRevision,
        'lines' => [
            [
                'raw_name' => 'LAPTE PROASPAT',
                'category' => ShoppingCategory::Dairy->value,
                'quantity' => 1,
                'is_ignored' => false,
            ],
        ],
    ]);

    $afterFirst = $receipt->fresh('lines');
    expect((int) $afterFirst->revision)->toBe($initialRevision + 1)
        ->and($afterFirst->lines)->toHaveCount(1)
        ->and($afterFirst->lines[0]->raw_name)->toBe('LAPTE PROASPAT');

    // Second editor submits lines-only edit with the stale revision -> rejected with ValidationException.
    try {
        app(ConfirmShoppingReceipt::class)->handle($receipt, $secondEditor, [
            'expected_revision' => $initialRevision,
            'lines' => [
                [
                    'raw_name' => 'STALE OVERWRITE',
                    'category' => ShoppingCategory::Other->value,
                    'quantity' => 1,
                    'is_ignored' => false,
                ],
            ],
        ]);
        $this->fail('Expected ValidationException was not thrown.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('expected_revision');
    }

    $afterSecond = $receipt->fresh('lines');
    expect((int) $afterSecond->revision)->toBe($initialRevision + 1)
        ->and($afterSecond->lines)->toHaveCount(1)
        ->and($afterSecond->lines[0]->raw_name)->toBe('LAPTE PROASPAT');
});

test('confirming a receipt allows explicitly clearing purchased_at and avoids duplicate inline store or item creation', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);

    $receiptOne = Receipt::factory()->onCalendar($calendar)->review()->create([
        'purchased_at' => '2026-12-18',
    ]);
    $receiptTwo = Receipt::factory()->onCalendar($calendar)->review()->create([
        'purchased_at' => '2026-12-19',
    ]);

    app(ConfirmShoppingReceipt::class)->handle($receiptOne, $owner, [
        'new_store_name' => 'Mega Image',
        'purchased_at' => null,
        'lines' => [
            [
                'create_catalog_item' => true,
                'catalog_item_name' => 'Roșii',
                'raw_name' => 'ROSII ROMANESTI',
                'category' => ShoppingCategory::Produce->value,
                'quantity' => 1,
                'is_ignored' => false,
            ],
        ],
    ]);

    app(ConfirmShoppingReceipt::class)->handle($receiptTwo, $owner, [
        'new_store_name' => 'mega image',
        'lines' => [
            [
                'create_catalog_item' => true,
                'catalog_item_name' => 'Rosii',
                'raw_name' => 'ROSII BIO',
                'category' => ShoppingCategory::Produce->value,
                'quantity' => 1,
                'is_ignored' => false,
            ],
        ],
    ]);

    expect($receiptOne->fresh()->purchased_at)->toBeNull()
        ->and(Store::query()->inCalendar($calendar)->count())->toBe(1)
        ->and(ShoppingItem::query()->inCalendar($calendar)->count())->toBe(1);
});

test('confirming or updating a receipt clears snoozed_until on purchased items while leaving non-purchased or ignored items intact', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $snoozeUntil = now()->addDays(5)->startOfSecond();

    $purchasedItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Lapte',
        'snoozed_until' => $snoozeUntil,
    ]);
    $ignoredItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Garanție SGR',
        'snoozed_until' => $snoozeUntil,
    ]);
    $unpurchasedItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Cafea',
        'snoozed_until' => $snoozeUntil,
    ]);
    $laterPurchasedItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Unt',
        'snoozed_until' => $snoozeUntil,
    ]);
    $otherCalendarItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create([
        'name' => 'Lapte',
        'snoozed_until' => $snoozeUntil,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [
            [
                'shopping_item_id' => $purchasedItem->id,
                'raw_name' => 'LAPTE 1L',
                'category' => ShoppingCategory::Dairy->value,
                'quantity' => 1,
                'is_ignored' => false,
            ],
            [
                'shopping_item_id' => $ignoredItem->id,
                'raw_name' => 'GARANTIE SGR',
                'category' => ShoppingCategory::Other->value,
                'quantity' => 1,
                'is_ignored' => true,
            ],
        ],
    ]);

    expect($purchasedItem->fresh()->snoozed_until)->toBeNull()
        ->and($purchasedItem->fresh()->isSnoozed())->toBeFalse()
        ->and($ignoredItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue()
        ->and($ignoredItem->fresh()->isSnoozed())->toBeTrue()
        ->and($unpurchasedItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue()
        ->and($laterPurchasedItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue()
        ->and($otherCalendarItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue();

    // Updating an already-confirmed receipt also clears snoozed_until on newly included non-ignored items.
    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [
            [
                'shopping_item_id' => $laterPurchasedItem->id,
                'raw_name' => 'UNT 200G',
                'category' => ShoppingCategory::Dairy->value,
                'quantity' => 1,
                'is_ignored' => false,
            ],
        ],
    ]);

    expect($laterPurchasedItem->fresh()->snoozed_until)->toBeNull()
        ->and($unpurchasedItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue();
});

test('the snoozed_until migration adds a nullable timestamp column and rolls back cleanly', function () {
    $migration = require database_path('migrations/2026_12_28_090000_add_snoozed_until_to_shopping_items_table.php');

    $columnsBefore = collect(Schema::getColumns('shopping_items'))->keyBy('name');
    expect($columnsBefore->has('snoozed_until'))->toBeTrue()
        ->and($columnsBefore['snoozed_until']['nullable'])->toBeTrue();

    $migration->down();
    expect(Schema::hasColumn('shopping_items', 'snoozed_until'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('shopping_items', 'snoozed_until'))->toBeTrue();

    $restored = collect(Schema::getColumns('shopping_items'))->keyBy('name');
    expect($restored['snoozed_until']['nullable'])->toBeTrue();

    $calendar = calendarFor(User::factory()->create());
    $until = Carbon::parse('2026-12-28 12:00:00');
    $item = ShoppingItem::create([
        'calendar_id' => $calendar->id,
        'name' => 'Lapte',
        'category' => ShoppingCategory::Dairy,
        'snoozed_until' => $until,
    ])->fresh();

    expect($item->snoozed_until)->toBeInstanceOf(CarbonInterface::class)
        ->and($item->snoozed_until->equalTo($until))->toBeTrue();
});

test('shopping item isSnoozed handles null, past, equal-to-now and future snooze boundaries', function () {
    $calendar = calendarFor(User::factory()->create());
    $now = Carbon::parse('2026-12-28 10:00:00');

    $neverSnoozed = ShoppingItem::factory()->onCalendar($calendar)->create(['snoozed_until' => null]);
    $past = ShoppingItem::factory()->onCalendar($calendar)->create(['snoozed_until' => $now->copy()->subSecond()]);
    $exactBoundary = ShoppingItem::factory()->onCalendar($calendar)->create(['snoozed_until' => $now->copy()]);
    $future = ShoppingItem::factory()->onCalendar($calendar)->create(['snoozed_until' => $now->copy()->addSecond()]);

    expect($neverSnoozed->fresh()->snoozed_until)->toBeNull()
        ->and($neverSnoozed->fresh()->isSnoozed($now))->toBeFalse()
        ->and($past->fresh()->isSnoozed($now))->toBeFalse()
        ->and($exactBoundary->fresh()->isSnoozed($now))->toBeFalse()
        ->and($future->fresh()->isSnoozed($now))->toBeTrue();

    Carbon::setTestNow($now);

    try {
        expect($neverSnoozed->fresh()->isSnoozed())->toBeFalse()
            ->and($past->fresh()->isSnoozed())->toBeFalse()
            ->and($exactBoundary->fresh()->isSnoozed())->toBeFalse()
            ->and($future->fresh()->isSnoozed())->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('shopping config defines replenishment and planner defaults', function () {
    expect(config('shopping.replenishment'))->toBe([
        'min_purchases' => 2,
        'min_lead_days' => 2,
        'max_lead_days' => 5,
        'lead_ratio' => 0.2,
        'default_snooze_days' => 7,
    ])
        ->and(array_keys(config('shopping.planner')))->toEqualCanonicalizing([
            'driver', 'base_url', 'api_key', 'model', 'timeout',
        ])
        ->and(config('shopping.planner.driver'))->toBe('null')
        ->and(config('shopping.planner.timeout'))->toBe(120)
        ->and(config('shopping.planner.base_url'))->toBeString()->not->toBeEmpty()
        ->and(config('shopping.planner.model'))->toBeString()->not->toBeEmpty()
        ->and(array_key_exists('api_key', config('shopping.planner')))->toBeTrue();
});

test('confirming a receipt without a lines payload clears snoozes on existing non-ignored lines only', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $snoozeUntil = now()->addDays(5)->startOfSecond();

    $purchasedItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Lapte',
        'snoozed_until' => $snoozeUntil,
    ]);
    $ignoredItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Garanție SGR',
        'snoozed_until' => $snoozeUntil,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();
    $receipt->lines()->create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $purchasedItem->id,
        'line_order' => 1,
        'raw_name' => 'LAPTE 1L',
        'category' => ShoppingCategory::Dairy,
        'quantity' => 1,
        'is_ignored' => false,
    ]);
    $receipt->lines()->create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $ignoredItem->id,
        'line_order' => 2,
        'raw_name' => 'GARANTIE SGR',
        'category' => ShoppingCategory::Other,
        'quantity' => 1,
        'is_ignored' => true,
    ]);

    app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'total_amount' => 20.00,
    ]);

    expect($purchasedItem->fresh()->snoozed_until)->toBeNull()
        ->and($ignoredItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue();
});

test('confirming a receipt referencing another calendar item rejects the line without clearing its snooze', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);
    $snoozeUntil = now()->addDays(5)->startOfSecond();

    $otherCalendarItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create([
        'name' => 'Lapte',
        'snoozed_until' => $snoozeUntil,
    ]);
    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    expect(fn () => app(ConfirmShoppingReceipt::class)->handle($receipt, $owner, [
        'lines' => [[
            'shopping_item_id' => $otherCalendarItem->id,
            'raw_name' => 'LAPTE 1L',
            'category' => ShoppingCategory::Dairy->value,
            'quantity' => 1,
            'is_ignored' => false,
        ]],
    ]))->toThrow(ModelNotFoundException::class);

    expect($otherCalendarItem->fresh()->snoozed_until?->equalTo($snoozeUntil))->toBeTrue()
        ->and($otherCalendarItem->fresh()->isSnoozed())->toBeTrue()
        ->and($receipt->fresh()->status)->toBe(ReceiptStatus::Review);
});
