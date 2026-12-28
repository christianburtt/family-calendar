<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Services\CadenceSuggestion;
use App\Shopping\Services\ReplenishmentCadenceService;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
});

function createConfirmedLine(
    Calendar $calendar,
    ShoppingItem $item,
    ?string $purchasedAt,
    ?Store $store = null,
    ?float $unitPrice = null,
    bool $isIgnored = false,
    ?string $confirmedAt = null,
): ReceiptLine {
    $receipt = Receipt::factory()
        ->onCalendar($calendar)
        ->confirmed()
        ->create([
            'store_id' => $store?->id,
            'purchased_at' => $purchasedAt,
            'confirmed_at' => $confirmedAt ?? ($purchasedAt !== null ? "{$purchasedAt} 12:00:00" : '2026-12-01 12:00:00'),
            'currency' => 'RON',
        ]);

    return ReceiptLine::factory()
        ->forReceipt($receipt)
        ->create([
            'shopping_item_id' => $item->id,
            'unit_price' => $unitPrice,
            'line_total' => $unitPrice,
            'quantity' => 1,
            'is_ignored' => $isIgnored,
        ]);
}

test('calculates median purchase interval with outlier immunity and same-day deduplication', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Whole Milk',
        'category' => ShoppingCategory::Dairy,
        'default_quantity' => 2,
        'default_unit' => 'L',
    ]);

    // Purchase dates: Dec 1, Dec 6 (+5), Dec 6 (same-day duplicate!), Dec 11 (+5), Dec 31 (+20 vacation outlier)
    // Unique dates: Dec 1, Dec 6, Dec 11, Dec 31 => gaps [5, 5, 20] => median = 5
    createConfirmedLine($calendar, $milk, '2026-12-01');
    createConfirmedLine($calendar, $milk, '2026-12-06');
    createConfirmedLine($calendar, $milk, '2026-12-06');
    createConfirmedLine($calendar, $milk, '2026-12-11');
    createConfirmedLine($calendar, $milk, '2026-12-31');

    // Bread: even number of gaps [4, 5, 6, 30] => middle (5 + 6) / 2 = 5.5 -> rounded to 6
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sourdough Bread',
        'category' => ShoppingCategory::Bakery,
    ]);
    createConfirmedLine($calendar, $bread, '2026-11-01');
    createConfirmedLine($calendar, $bread, '2026-11-05');
    createConfirmedLine($calendar, $bread, '2026-11-11');
    createConfirmedLine($calendar, $bread, '2026-11-16');
    createConfirmedLine($calendar, $bread, '2026-12-16');

    // Eggs: bought twice on the SAME day only => 1 distinct purchase date => below min_purchases (2)
    $eggs = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Eggs']);
    createConfirmedLine($calendar, $eggs, '2026-12-20');
    createConfirmedLine($calendar, $eggs, '2026-12-20');

    // Coffee: uses confirmed_at fallback when purchased_at is null
    $coffee = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Coffee Beans']);
    createConfirmedLine($calendar, $coffee, null, confirmedAt: '2026-12-01 09:00:00');
    createConfirmedLine($calendar, $coffee, null, confirmedAt: '2026-12-15 18:30:00');

    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, Carbon::parse('2027-01-06 10:00:00'));

    expect($catalog)->toHaveKeys([$milk->id, $bread->id, $coffee->id])
        ->not->toHaveKey($eggs->id);

    $milkCadence = $catalog[$milk->id];
    expect($milkCadence)->toBeInstanceOf(CadenceSuggestion::class)
        ->and($milkCadence->intervalDays)->toBe(5)
        ->and($milkCadence->intervalSource)->toBe('learned')
        ->and($milkCadence->purchaseCount)->toBe(4)
        ->and($milkCadence->lastPurchasedAt)->toBe('2026-12-31')
        ->and($milkCadence->daysSincePurchase)->toBe(6)
        ->and($milkCadence->nextDueAt)->toBe('2027-01-05')
        ->and($milkCadence->daysUntilDue)->toBe(-1)
        ->and($milkCadence->urgency)->toBe('overdue')
        ->and($milkCadence->reason)->toBe('Last bought 6 days ago · usually every 5 days');

    expect($catalog[$bread->id]->intervalDays)->toBe(6)
        ->and($catalog[$coffee->id]->intervalDays)->toBe(14);
});

test('manual restock_interval_days overrides learned interval and handles 0, 1, and 2+ purchases', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $now = Carbon::parse('2026-12-20 12:00:00');

    // 0 purchases: shown in cadenceForCatalog as ok without nagging in dueSuggestions
    $filter = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Water Filter',
        'restock_interval_days' => 30,
    ]);

    // 1 purchase (8 days ago, manual 7 days): overdue by 1 day
    $detergent = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Detergent',
        'restock_interval_days' => 7,
    ]);
    createConfirmedLine($calendar, $detergent, '2026-12-12');

    // 2+ purchases (learned would be 14 days, manual overrides to 3 days)
    $bananas = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Bananas',
        'restock_interval_days' => 3,
    ]);
    createConfirmedLine($calendar, $bananas, '2026-12-03');
    createConfirmedLine($calendar, $bananas, '2026-12-17');

    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, $now);
    $due = $service->dueSuggestions($calendar, $now);

    expect($catalog[$filter->id]->intervalDays)->toBe(30)
        ->and($catalog[$filter->id]->intervalSource)->toBe('manual')
        ->and($catalog[$filter->id]->confidence)->toBe('manual')
        ->and($catalog[$filter->id]->purchaseCount)->toBe(0)
        ->and($catalog[$filter->id]->lastPurchasedAt)->toBeNull()
        ->and($catalog[$filter->id]->nextDueAt)->toBeNull()
        ->and($catalog[$filter->id]->urgency)->toBe('ok')
        ->and($catalog[$filter->id]->reason)->toBe('Manual cadence: every 30 days');

    expect($catalog[$detergent->id]->intervalSource)->toBe('manual')
        ->and($catalog[$detergent->id]->confidence)->toBe('manual')
        ->and($catalog[$detergent->id]->purchaseCount)->toBe(1)
        ->and($catalog[$detergent->id]->nextDueAt)->toBe('2026-12-19')
        ->and($catalog[$detergent->id]->daysUntilDue)->toBe(-1)
        ->and($catalog[$detergent->id]->urgency)->toBe('overdue');

    expect($catalog[$bananas->id]->intervalDays)->toBe(3)
        ->and($catalog[$bananas->id]->intervalSource)->toBe('manual')
        ->and($catalog[$bananas->id]->confidence)->toBe('manual')
        ->and($catalog[$bananas->id]->nextDueAt)->toBe('2026-12-20')
        ->and($catalog[$bananas->id]->daysUntilDue)->toBe(0)
        ->and($catalog[$bananas->id]->urgency)->toBe('overdue');

    $dueIds = array_map(static fn (CadenceSuggestion $s): int => $s->shoppingItemId, $due);
    expect($dueIds)->toBe([$detergent->id, $bananas->id])
        ->not->toContain($filter->id);
});

test('assigns confidence levels based on distinct purchase dates', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $low = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Low']);
    $medium3 = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Medium 3']);
    $medium4 = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Medium 4']);
    $high5 = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'High 5']);

    foreach (['2026-12-01', '2026-12-08'] as $date) {
        createConfirmedLine($calendar, $low, $date);
    }

    foreach (['2026-12-01', '2026-12-08', '2026-12-15'] as $date) {
        createConfirmedLine($calendar, $medium3, $date);
    }

    foreach (['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'] as $date) {
        createConfirmedLine($calendar, $medium4, $date);
    }

    foreach (['2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'] as $date) {
        createConfirmedLine($calendar, $high5, $date);
    }

    $catalog = app(ReplenishmentCadenceService::class)->cadenceForCatalog($calendar, Carbon::parse('2026-12-23'));

    expect($catalog[$low->id]->confidence)->toBe('low')
        ->and($catalog[$medium3->id]->confidence)->toBe('medium')
        ->and($catalog[$medium4->id]->confidence)->toBe('medium')
        ->and($catalog[$high5->id]->confidence)->toBe('high');
});

test('classifies overdue, due_soon, and ok urgency boundaries and sorts dueSuggestions', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    // 5-day interval => lead_days = min(5, max(2, round(5 * 0.2))) = 2
    $overdue = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Overdue Item',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $overdue, '2026-12-14'); // due 2026-12-19 => daysUntilDue = -1

    $dueToday = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Due Today Item',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $dueToday, '2026-12-15'); // due 2026-12-20 => daysUntilDue = 0

    $dueSoonEdge = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Due Soon Edge',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $dueSoonEdge, '2026-12-17'); // due 2026-12-22 => daysUntilDue = 2 (<= 2)

    $okEdge = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'OK Edge',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $okEdge, '2026-12-18'); // due 2026-12-23 => daysUntilDue = 3 (> 2)

    // 30-day interval => lead_days = min(5, max(2, round(30 * 0.2))) = 5
    $longDueSoon = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Long Interval Due Soon',
        'restock_interval_days' => 30,
    ]);
    createConfirmedLine($calendar, $longDueSoon, '2026-11-25'); // due 2026-12-25 => daysUntilDue = 5 (<= 5)

    $longOk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Long Interval OK',
        'restock_interval_days' => 30,
    ]);
    createConfirmedLine($calendar, $longOk, '2026-11-26'); // due 2026-12-26 => daysUntilDue = 6 (> 5)

    $now = Carbon::parse('2026-12-20 08:00:00');
    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, $now);
    $due = $service->dueSuggestions($calendar, $now);

    expect($catalog[$overdue->id]->urgency)->toBe('overdue')
        ->and($catalog[$dueToday->id]->urgency)->toBe('overdue')
        ->and($catalog[$dueSoonEdge->id]->urgency)->toBe('due_soon')
        ->and($catalog[$okEdge->id]->urgency)->toBe('ok')
        ->and($catalog[$longDueSoon->id]->urgency)->toBe('due_soon')
        ->and($catalog[$longOk->id]->urgency)->toBe('ok');

    $dueIds = array_map(static fn (CadenceSuggestion $s): int => $s->shoppingItemId, $due);
    expect($dueIds)->toBe([
        $overdue->id,
        $dueToday->id,
        $dueSoonEdge->id,
        $longDueSoon->id,
    ]);
});

test('excludes unchecked list items and active snoozes and re-includes them once resolved', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $now = Carbon::parse('2026-12-20 12:00:00');

    $onListItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Butter',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $onListItem, '2026-12-10');

    $listEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $onListItem->id,
        'name' => 'Butter',
        'is_checked' => false,
    ]);

    $snoozedItem = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Olive Oil',
        'restock_interval_days' => 5,
        'snoozed_until' => $now->copy()->addDays(2),
    ]);
    createConfirmedLine($calendar, $snoozedItem, '2026-12-10');

    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, $now);

    expect($catalog[$onListItem->id]->alreadyOnList)->toBeTrue()
        ->and($catalog[$snoozedItem->id]->isSnoozed)->toBeTrue()
        ->and($service->dueSuggestions($calendar, $now))->toBeEmpty();

    // Check off list entry -> Butter re-appears
    $listEntry->update(['is_checked' => true, 'checked_at' => $now]);
    $dueAfterCheck = $service->dueSuggestions($calendar, $now);
    expect(array_map(static fn (CadenceSuggestion $s): int => $s->shoppingItemId, $dueAfterCheck))
        ->toBe([$onListItem->id]);

    // Advance time to exact snooze expiry -> Olive Oil re-appears (snoozed_until <= $now)
    $afterSnooze = $now->copy()->addDays(2);
    $dueAfterSnooze = $service->dueSuggestions($calendar, $afterSnooze);
    expect(array_map(static fn (CadenceSuggestion $s): int => $s->shoppingItemId, $dueAfterSnooze))
        ->toBe([$onListItem->id, $snoozedItem->id]);
});

test('excludes ignored receipt lines and non-confirmed receipts', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Yogurt']);

    // One valid confirmed line
    createConfirmedLine($calendar, $item, '2026-12-01');
    // One ignored confirmed line
    createConfirmedLine($calendar, $item, '2026-12-06', isIgnored: true);

    // One unconfirmed (review) receipt line
    $reviewReceipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'purchased_at' => '2026-12-11',
    ]);
    ReceiptLine::factory()->forReceipt($reviewReceipt)->create([
        'shopping_item_id' => $item->id,
        'is_ignored' => false,
    ]);

    // One pending receipt line
    $pendingReceipt = Receipt::factory()->onCalendar($calendar)->pending()->create([
        'purchased_at' => '2026-12-16',
    ]);
    ReceiptLine::factory()->forReceipt($pendingReceipt)->create([
        'shopping_item_id' => $item->id,
        'is_ignored' => false,
    ]);

    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, Carbon::parse('2026-12-20'));

    expect($catalog)->toBeEmpty();
});

test('enriches suggestions with price summaries, recommended store fallback, and isolates calendars', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl', 'color' => '#2563eb']);
    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland', 'color' => '#e11d48']);
    $otherStore = Store::factory()->onCalendar($otherCalendar)->create(['name' => 'Lidl', 'color' => '#000000']);

    // Item with no preferred store -> falls back to best-price store (Lidl)
    $cheese = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Cheese',
        'preferred_store_id' => null,
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $cheese, '2026-12-10', store: $kaufland, unitPrice: 18.50);
    createConfirmedLine($calendar, $cheese, '2026-12-15', store: $lidl, unitPrice: 14.00);

    // Item with preferred store (Kaufland) even though Lidl was cheaper -> keeps preferred store
    $coffee = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Coffee',
        'preferred_store_id' => $kaufland->id,
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $coffee, '2026-12-10', store: $lidl, unitPrice: 20.00);
    createConfirmedLine($calendar, $coffee, '2026-12-15', store: $kaufland, unitPrice: 25.00);

    // Item with unlinked raw store name -> bestPriceStoreId remains null even if a Store shares the name
    $tea = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Green Tea',
        'preferred_store_id' => null,
        'restock_interval_days' => 5,
    ]);
    $rawReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => null,
        'store_name_raw' => 'Lidl',
        'purchased_at' => '2026-12-15',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($rawReceipt)->create([
        'shopping_item_id' => $tea->id,
        'unit_price' => 9.50,
        'line_total' => 9.50,
        'quantity' => 1,
    ]);

    // Other calendar item must never appear in $calendar
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create([
        'name' => 'Secret Item',
        'restock_interval_days' => 2,
    ]);
    createConfirmedLine($otherCalendar, $otherItem, '2026-12-01', store: $otherStore, unitPrice: 5.00);

    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, Carbon::parse('2026-12-20'));

    expect($catalog)->toHaveKeys([$cheese->id, $coffee->id, $tea->id])
        ->not->toHaveKey($otherItem->id);

    $teaSuggestion = $catalog[$tea->id];
    expect($teaSuggestion->bestPrice)->toBe(9.5)
        ->and($teaSuggestion->bestPriceStoreId)->toBeNull()
        ->and($teaSuggestion->bestPriceStoreName)->toBe('Lidl')
        ->and($teaSuggestion->recommendedStoreId)->toBeNull()
        ->and($teaSuggestion->recommendedStoreName)->toBe('Lidl');

    $cheeseSuggestion = $catalog[$cheese->id];
    expect($cheeseSuggestion->preferredStoreId)->toBeNull()
        ->and($cheeseSuggestion->recommendedStoreId)->toBe($lidl->id)
        ->and($cheeseSuggestion->recommendedStoreName)->toBe('Lidl')
        ->and($cheeseSuggestion->recommendedStoreColor)->toBe('#2563eb')
        ->and($cheeseSuggestion->bestPrice)->toBe(14.0)
        ->and($cheeseSuggestion->bestPriceStoreId)->toBe($lidl->id)
        ->and($cheeseSuggestion->bestPriceStoreName)->toBe('Lidl')
        ->and($cheeseSuggestion->currency)->toBe('RON')
        ->and($cheeseSuggestion->toArray())->toMatchArray([
            'shopping_item_id' => $cheese->id,
            'name' => 'Cheese',
            'recommended_store_id' => $lidl->id,
            'best_price' => 14.0,
            'best_price_store_id' => $lidl->id,
            'currency' => 'RON',
            'urgency' => 'overdue',
        ]);

    $coffeeSuggestion = $catalog[$coffee->id];
    expect($coffeeSuggestion->preferredStoreId)->toBe($kaufland->id)
        ->and($coffeeSuggestion->recommendedStoreId)->toBe($kaufland->id)
        ->and($coffeeSuggestion->recommendedStoreName)->toBe('Kaufland')
        ->and($coffeeSuggestion->bestPrice)->toBe(20.0)
        ->and($coffeeSuggestion->bestPriceStoreId)->toBe($lidl->id)
        ->and($coffeeSuggestion->bestPriceStoreName)->toBe('Lidl');
});

test('strictly scopes receipt history and list state to the requested calendar', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $item = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Rice',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $item, '2026-12-10');

    // Receipt lives in the other calendar even though the line claims this one.
    $foreignReceipt = Receipt::factory()->onCalendar($otherCalendar)->confirmed()->create([
        'purchased_at' => '2026-12-15',
        'confirmed_at' => '2026-12-15 12:00:00',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($foreignReceipt)->create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $item->id,
        'is_ignored' => false,
    ]);

    // Receipt lives in this calendar even though the line claims the other one.
    $ownReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'purchased_at' => '2026-12-18',
        'confirmed_at' => '2026-12-18 12:00:00',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($ownReceipt)->create([
        'calendar_id' => $otherCalendar->id,
        'shopping_item_id' => $item->id,
        'is_ignored' => false,
    ]);

    // An unchecked list entry in the other calendar must not hide this item.
    ShoppingListEntry::factory()->onCalendar($otherCalendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Rice',
        'is_checked' => false,
    ]);

    $now = Carbon::parse('2026-12-20 12:00:00');
    $service = app(ReplenishmentCadenceService::class);
    $catalog = $service->cadenceForCatalog($calendar, $now);

    expect($catalog)->toHaveKey($item->id)
        ->and($catalog[$item->id]->purchaseCount)->toBe(1)
        ->and($catalog[$item->id]->lastPurchasedAt)->toBe('2026-12-10')
        ->and($catalog[$item->id]->nextDueAt)->toBe('2026-12-15')
        ->and($catalog[$item->id]->alreadyOnList)->toBeFalse();

    $due = $service->dueSuggestions($calendar, $now);
    expect(array_map(static fn (CadenceSuggestion $s): int => $s->shoppingItemId, $due))
        ->toBe([$item->id]);
});

test('skips undated confirmed receipts and deduplicates same-day purchases across date sources', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $undated = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Undated Item',
        'restock_interval_days' => 5,
    ]);

    $undatedReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'purchased_at' => null,
        'confirmed_at' => null,
    ]);
    ReceiptLine::factory()->forReceipt($undatedReceipt)->create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $undated->id,
        'is_ignored' => false,
    ]);

    $deduped = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Deduped Item',
        'restock_interval_days' => 5,
    ]);
    createConfirmedLine($calendar, $deduped, '2026-12-10');
    createConfirmedLine($calendar, $deduped, null, confirmedAt: '2026-12-10 23:30:00');

    $catalog = app(ReplenishmentCadenceService::class)
        ->cadenceForCatalog($calendar, Carbon::parse('2026-12-20 12:00:00'));

    expect($catalog[$undated->id]->purchaseCount)->toBe(0)
        ->and($catalog[$undated->id]->lastPurchasedAt)->toBeNull()
        ->and($catalog[$undated->id]->daysSincePurchase)->toBeNull()
        ->and($catalog[$undated->id]->nextDueAt)->toBeNull()
        ->and($catalog[$undated->id]->daysUntilDue)->toBeNull()
        ->and($catalog[$undated->id]->urgency)->toBe('ok');

    expect($catalog[$deduped->id]->purchaseCount)->toBe(1)
        ->and($catalog[$deduped->id]->lastPurchasedAt)->toBe('2026-12-10')
        ->and($catalog[$deduped->id]->nextDueAt)->toBe('2026-12-15');
});

test('serializes every cadence suggestion field in toArray', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $snoozeUntil = Carbon::parse('2026-12-25 12:00:00');
    $item = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sparkling Water',
        'category' => ShoppingCategory::Beverages,
        'default_quantity' => 2.5,
        'default_unit' => 'L',
        'restock_interval_days' => 7,
        'snoozed_until' => $snoozeUntil,
    ]);
    createConfirmedLine($calendar, $item, '2026-12-10');

    $catalog = app(ReplenishmentCadenceService::class)
        ->cadenceForCatalog($calendar, Carbon::parse('2026-12-20 12:00:00'));

    expect($catalog[$item->id]->toArray())->toBe([
        'shopping_item_id' => $item->id,
        'name' => 'Sparkling Water',
        'category' => 'beverages',
        'category_label' => 'Beverages',
        'preferred_store_id' => null,
        'preferred_store_name' => null,
        'preferred_store_color' => null,
        'recommended_store_id' => null,
        'recommended_store_name' => null,
        'recommended_store_color' => null,
        'default_quantity' => 2.5,
        'default_unit' => 'L',
        'interval_days' => 7,
        'interval_source' => 'manual',
        'confidence' => 'manual',
        'purchase_count' => 1,
        'last_purchased_at' => '2026-12-10',
        'days_since_purchase' => 10,
        'next_due_at' => '2026-12-17',
        'days_until_due' => -3,
        'urgency' => 'overdue',
        'reason' => 'Manual cadence: every 7 days',
        'best_price' => null,
        'best_price_store_id' => null,
        'best_price_store_name' => null,
        'currency' => null,
        'is_snoozed' => true,
        'snoozed_until' => $snoozeUntil->toIso8601String(),
        'already_on_list' => false,
    ]);
});

test('formats learned reason labels for purchases today and yesterday and singular manual cadence', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $now = Carbon::parse('2026-12-20 12:00:00');

    $today = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Today']);
    createConfirmedLine($calendar, $today, '2026-12-10');
    createConfirmedLine($calendar, $today, '2026-12-20');

    $yesterday = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Yesterday']);
    createConfirmedLine($calendar, $yesterday, '2026-12-10');
    createConfirmedLine($calendar, $yesterday, '2026-12-19');

    $daily = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Daily',
        'restock_interval_days' => 1,
    ]);

    $catalog = app(ReplenishmentCadenceService::class)->cadenceForCatalog($calendar, $now);

    expect($catalog[$today->id]->reason)->toBe('Last bought today · usually every 10 days')
        ->and($catalog[$yesterday->id]->reason)->toBe('Last bought 1 day ago · usually every 9 days')
        ->and($catalog[$daily->id]->reason)->toBe('Manual cadence: every 1 day');
});

test('returns no cadence or due suggestions when the calendar has no catalog items', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $service = app(ReplenishmentCadenceService::class);
    $now = Carbon::parse('2026-12-20 12:00:00');

    expect($service->cadenceForCatalog($calendar, $now))->toBe([])
        ->and($service->dueSuggestions($calendar, $now))->toBe([]);
});
