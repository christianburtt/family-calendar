<?php

use App\Models\Calendar;
use App\Models\CalendarUser;
use App\Models\User;
use App\Shopping\Http\Controllers\ShoppingInsightsController;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use App\Shopping\Services\ShoppingInsightsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

afterEach(function () {
    Carbon::setTestNow();
});

test('monthly spend aggregates confirmed receipts by currency, month, and store and excludes non-confirmed or out-of-window receipts', function () {
    Carbon::setTestNow('2026-12-20 12:00:00');

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland', 'color' => '#e11d48']);
    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl', 'color' => '#2563eb']);

    // Two confirmed RON receipts at Kaufland in 2026-12
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-05',
        'currency' => 'RON',
        'total_amount' => 120.50,
    ]);
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-18',
        'currency' => 'RON',
        'total_amount' => 79.50,
    ]);

    // Confirmed RON receipt at Lidl in 2026-12 (uses confirmed_at fallback when purchased_at is null)
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => null,
        'confirmed_at' => '2026-12-10 10:00:00',
        'currency' => 'RON',
        'total_amount' => 85.00,
    ]);

    // Confirmed RON receipt in 2026-11 with no linked store (uses store_name_raw)
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => null,
        'store_name_raw' => 'PROFI CITY',
        'purchased_at' => '2026-11-15',
        'currency' => 'RON',
        'total_amount' => 42.25,
    ]);

    // Confirmed EUR receipt in 2026-12
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-12',
        'currency' => 'EUR',
        'total_amount' => 30.00,
    ]);

    // Non-confirmed receipts must be excluded
    Receipt::factory()->onCalendar($calendar)->pending()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-19',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);
    Receipt::factory()->onCalendar($calendar)->processing()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-19',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);
    Receipt::factory()->onCalendar($calendar)->review()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-19',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);
    Receipt::factory()->onCalendar($calendar)->failed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-19',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);

    // Out-of-window receipt (7 months ago when months=6)
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-05-15',
        'currency' => 'RON',
        'total_amount' => 500.00,
    ]);

    // Other calendar receipt must be excluded
    Receipt::factory()->onCalendar($otherCalendar)->confirmed()->create([
        'purchased_at' => '2026-12-15',
        'currency' => 'RON',
        'total_amount' => 777.00,
    ]);

    $spend = app(ShoppingInsightsService::class)->monthlySpend($calendar, 6);

    expect($spend)->toHaveKeys(['RON', 'EUR'])
        ->and($spend['RON'])->toHaveCount(2)
        ->and($spend['RON'][0]['month'])->toBe('2026-12')
        ->and($spend['RON'][0]['total'])->toBe(285.0)
        ->and($spend['RON'][0]['receipt_count'])->toBe(3)
        ->and($spend['RON'][0]['stores'])->toBe([
            [
                'id' => $kaufland->id,
                'name' => 'Kaufland',
                'color' => '#e11d48',
                'total' => 200.0,
                'receipt_count' => 2,
            ],
            [
                'id' => $lidl->id,
                'name' => 'Lidl',
                'color' => '#2563eb',
                'total' => 85.0,
                'receipt_count' => 1,
            ],
        ])
        ->and($spend['RON'][1]['month'])->toBe('2026-11')
        ->and($spend['RON'][1]['total'])->toBe(42.25)
        ->and($spend['RON'][1]['stores'][0]['name'])->toBe('PROFI CITY')
        ->and($spend['EUR'])->toHaveCount(1)
        ->and($spend['EUR'][0]['total'])->toBe(30.0);
});

test('item price history orders by purchase date desc, excludes ignored and non-confirmed lines, and computes best and last price', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland', 'color' => '#e11d48']);
    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl', 'color' => '#2563eb']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);

    $olderReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-11-01',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($olderReceipt)->create([
        'shopping_item_id' => $item->id,
        'quantity' => 2,
        'unit' => 'l',
        'unit_price' => 6.49,
        'line_total' => 12.98,
    ]);

    // Middle receipt has null purchased_at, falls back to confirmed_at
    $middleReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => null,
        'confirmed_at' => '2026-11-20 09:00:00',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($middleReceipt)->create([
        'shopping_item_id' => $item->id,
        'quantity' => 1,
        'unit' => 'l',
        'unit_price' => 7.20,
        'line_total' => 7.20,
    ]);

    // Newest confirmed receipt has unit_price null, falls back to line_total
    $newestReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-10',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($newestReceipt)->create([
        'shopping_item_id' => $item->id,
        'quantity' => 1,
        'unit' => 'l',
        'unit_price' => null,
        'line_total' => 7.50,
    ]);

    // Ignored line on confirmed receipt must be excluded
    ReceiptLine::factory()->forReceipt($newestReceipt)->create([
        'shopping_item_id' => $item->id,
        'unit_price' => 1.00,
        'line_total' => 1.00,
        'is_ignored' => true,
    ]);

    // Line on review (non-confirmed) receipt must be excluded
    $reviewReceipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-15',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($reviewReceipt)->create([
        'shopping_item_id' => $item->id,
        'unit_price' => 0.99,
        'line_total' => 0.99,
    ]);

    $history = app(ShoppingInsightsService::class)->itemPriceHistory($calendar, $item);

    expect($history['entries'])->toHaveCount(3)
        ->and($history['entries'][0]['receipt_id'])->toBe($newestReceipt->id)
        ->and($history['entries'][0]['date'])->toBe('2026-12-10')
        ->and($history['entries'][1]['receipt_id'])->toBe($middleReceipt->id)
        ->and($history['entries'][1]['date'])->toBe('2026-11-20')
        ->and($history['entries'][2]['receipt_id'])->toBe($olderReceipt->id)
        ->and($history['entries'][2]['date'])->toBe('2026-11-01')
        ->and($history['last_price'])->toMatchArray([
            'price' => 7.5,
            'currency' => 'RON',
            'date' => '2026-12-10',
            'store_name' => 'Kaufland',
        ])
        ->and($history['best_price'])->toMatchArray([
            'price' => 6.49,
            'currency' => 'RON',
            'date' => '2026-11-01',
            'store_name' => 'Lidl',
        ]);
});

test('catalog price summaries return last price, best price, best store name, and currency keyed by item id', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $mega = Store::factory()->onCalendar($calendar)->create(['name' => 'Mega Image']);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Pâine']);
    $unused = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Unt']);

    $r1 = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-01',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($r1)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 5.99,
        'line_total' => 5.99,
    ]);

    $r2 = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $mega->id,
        'purchased_at' => '2026-12-12',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($r2)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 6.80,
        'line_total' => 6.80,
    ]);
    ReceiptLine::factory()->forReceipt($r2)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 4.50,
        'line_total' => 4.50,
    ]);

    $summaries = app(ShoppingInsightsService::class)->catalogPriceSummaries($calendar);

    expect($summaries)->toHaveKeys([$milk->id, $bread->id])
        ->not->toHaveKey($unused->id)
        ->and($summaries[$milk->id])->toBe([
            'last_price' => 6.8,
            'best_price' => 5.99,
            'best_store_id' => $lidl->id,
            'best_store_name' => 'Lidl',
            'currency' => 'RON',
        ])
        ->and($summaries[$bread->id])->toBe([
            'last_price' => 4.5,
            'best_price' => 4.5,
            'best_store_id' => $mega->id,
            'best_store_name' => 'Mega Image',
            'currency' => 'RON',
        ]);
});

test('insights controller enforces calendar isolation for index and item history', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Secret']);

    $receipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'purchased_at' => '2026-12-10',
        'currency' => 'RON',
        'total_amount' => 25.00,
    ]);
    ReceiptLine::factory()->forReceipt($receipt)->create([
        'shopping_item_id' => $item->id,
        'unit_price' => 25.00,
        'line_total' => 25.00,
    ]);

    $this->actingAs($owner);
    $controller = app(ShoppingInsightsController::class);

    $request = Request::create('/shopping/insights', 'GET', ['item' => $item->id]);
    $request->setUserResolver(fn () => $owner);
    $request->attributes->set('shopping_calendar', $calendar);

    $response = $controller->index($request);
    $reflection = new ReflectionProperty($response, 'props');
    $props = $reflection->getValue($response);

    expect($props['selectedItem']['id'])->toBe($item->id)
        ->and($props['itemHistory']['last_price']['price'])->toBe(25.0)
        ->and($props['defaultCurrency'])->toBe(config('shopping.default_currency'));

    $jsonResponse = $controller->itemHistory($request, $item);
    $jsonData = $jsonResponse->getData(true);
    expect($jsonData['item']['id'])->toBe($item->id)
        ->and($jsonData['history']['entries'])->toHaveCount(1);

    // Cross-calendar item via ?item= must fail with 404 (ModelNotFoundException)
    $crossIndexRequest = Request::create('/shopping/insights', 'GET', ['item' => $otherItem->id]);
    $crossIndexRequest->setUserResolver(fn () => $owner);
    $crossIndexRequest->attributes->set('shopping_calendar', $calendar);

    expect(fn () => $controller->index($crossIndexRequest))
        ->toThrow(ModelNotFoundException::class);

    // Cross-calendar item via itemHistory() must fail with 404
    expect(fn () => $controller->itemHistory($request, $otherItem))
        ->toThrow(NotFoundHttpException::class);
});

test('best and last price derive per-unit price from line_total divided by quantity when unit_price is null', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Apă minerală']);

    // Older receipt: 1 unit @ 5.00
    $r1 = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-01',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($r1)->create([
        'shopping_item_id' => $item->id,
        'quantity' => 1,
        'unit' => 'buc',
        'unit_price' => 5.00,
        'line_total' => 5.00,
    ]);

    // Newer receipt: 3 units, unit_price = null, line_total = 12.00 => 4.00/unit (beats 5.00)
    $r2 = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-10',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($r2)->create([
        'shopping_item_id' => $item->id,
        'quantity' => 3,
        'unit' => 'buc',
        'unit_price' => null,
        'line_total' => 12.00,
    ]);

    $service = app(ShoppingInsightsService::class);
    $history = $service->itemPriceHistory($calendar, $item);
    $summaries = $service->catalogPriceSummaries($calendar);

    expect($history['last_price']['price'])->toBe(4.0)
        ->and($history['best_price'])->toMatchArray([
            'price' => 4.0,
            'store_name' => 'Lidl',
            'currency' => 'RON',
        ])
        ->and($summaries[$item->id])->toBe([
            'last_price' => 4.0,
            'best_price' => 4.0,
            'best_store_id' => $lidl->id,
            'best_store_name' => 'Lidl',
            'currency' => 'RON',
        ]);
});

test('monthly spend normalises currency codes, falls back to the default currency, and enforces the month window boundary', function () {
    Carbon::setTestNow('2026-12-20 12:00:00');
    config(['shopping.default_currency' => 'RON']);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    // Lower-case currency must group under the upper-case key.
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_name_raw' => 'LIDL',
        'purchased_at' => '2026-12-02',
        'currency' => 'eur',
        'total_amount' => 10.00,
    ]);

    // Blank currency falls back to the configured default.
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_name_raw' => 'KAUFLAND',
        'purchased_at' => '2026-12-03',
        'currency' => '',
        'total_amount' => 20.00,
    ]);

    // Exactly on the window boundary (cutoff = 2026-07-01 for 6 months) is included.
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_name_raw' => 'MEGA',
        'purchased_at' => '2026-07-01',
        'currency' => 'RON',
        'total_amount' => 30.00,
    ]);

    // One day before the window is excluded.
    Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_name_raw' => 'MEGA',
        'purchased_at' => '2026-06-30',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);

    $spend = app(ShoppingInsightsService::class)->monthlySpend($calendar, 6);

    expect($spend)->toHaveKeys(['EUR', 'RON'])
        ->and($spend)->not->toHaveKey('eur')
        ->and($spend['EUR'])->toHaveCount(1)
        ->and($spend['EUR'][0]['month'])->toBe('2026-12')
        ->and($spend['EUR'][0]['total'])->toBe(10.0)
        ->and($spend['EUR'][0]['stores'][0]['name'])->toBe('LIDL')
        ->and($spend['RON'])->toHaveCount(2)
        ->and($spend['RON'][0]['month'])->toBe('2026-12')
        ->and($spend['RON'][0]['total'])->toBe(20.0)
        ->and($spend['RON'][1]['month'])->toBe('2026-07')
        ->and($spend['RON'][1]['total'])->toBe(30.0);
});

test('item price history never mixes currencies when picking best price and excludes cross-calendar lines', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Pâine']);

    // Lapte: latest price is RON 7.00, older EUR price is numerically cheaper (3.00).
    $milkLatest = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-10',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($milkLatest)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 7.00,
        'line_total' => 7.00,
    ]);

    $milkOlder = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-11-01',
        'currency' => 'EUR',
    ]);
    ReceiptLine::factory()->forReceipt($milkOlder)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 3.00,
        'line_total' => 3.00,
    ]);

    // Bread: latest price is EUR 9.00, older EUR 8.00 and older RON 4.50.
    $breadLatest = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-12',
        'currency' => 'EUR',
    ]);
    ReceiptLine::factory()->forReceipt($breadLatest)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 9.00,
        'line_total' => 9.00,
    ]);

    $breadOlderEur = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-11-20',
        'currency' => 'EUR',
    ]);
    ReceiptLine::factory()->forReceipt($breadOlderEur)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 8.00,
        'line_total' => 8.00,
    ]);

    $breadOlderRon = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-11-10',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($breadOlderRon)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 4.50,
        'line_total' => 4.50,
    ]);

    // Cross-calendar receipt referencing the same catalog item must be excluded.
    $otherReceipt = Receipt::factory()->onCalendar($otherCalendar)->confirmed()->create([
        'purchased_at' => '2026-12-15',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($otherReceipt)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 0.50,
        'line_total' => 0.50,
    ]);

    // Line with the wrong calendar_id on a same-calendar receipt must be excluded.
    ReceiptLine::factory()->forReceipt($milkLatest)->onCalendar($otherCalendar)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 0.25,
        'line_total' => 0.25,
    ]);

    // Line with the current calendar_id but a receipt from another calendar must be excluded.
    ReceiptLine::factory()->forReceipt($otherReceipt)->onCalendar($calendar)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 0.10,
        'line_total' => 0.10,
    ]);

    $service = app(ShoppingInsightsService::class);

    $milkHistory = $service->itemPriceHistory($calendar, $milk);
    expect($milkHistory['entries'])->toHaveCount(2)
        ->and(array_column($milkHistory['entries'], 'currency'))->toBe(['RON', 'EUR'])
        ->and($milkHistory['last_price'])->toMatchArray([
            'price' => 7.0,
            'currency' => 'RON',
            'store_name' => 'Kaufland',
        ])
        ->and($milkHistory['best_price'])->toMatchArray([
            'price' => 7.0,
            'currency' => 'RON',
            'store_name' => 'Kaufland',
        ]);

    $breadHistory = $service->itemPriceHistory($calendar, $bread);
    expect($breadHistory['entries'])->toHaveCount(3)
        ->and($breadHistory['last_price'])->toMatchArray([
            'price' => 9.0,
            'currency' => 'EUR',
        ])
        ->and($breadHistory['best_price'])->toMatchArray([
            'price' => 8.0,
            'currency' => 'EUR',
            'store_name' => 'Kaufland',
        ]);
});

test('catalog price summaries exclude ignored, non-confirmed, unpriced, and cross-calendar lines and never mix currencies', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Pâine']);
    $coffee = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);
    $sugar = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Zahăr']);
    $unused = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Unt']);

    // Milk: RON 5.00 older, EUR 9.00 latest; cheaper ignored lines and non-confirmed lines must not win.
    $milkRon = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-11-01',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($milkRon)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 5.00,
        'line_total' => 5.00,
    ]);
    ReceiptLine::factory()->forReceipt($milkRon)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 1.00,
        'line_total' => 1.00,
        'is_ignored' => true,
    ]);

    $milkEur = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-12-10',
        'currency' => 'EUR',
    ]);
    ReceiptLine::factory()->forReceipt($milkEur)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 9.00,
        'line_total' => 9.00,
    ]);
    ReceiptLine::factory()->forReceipt($milkEur)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 2.00,
        'line_total' => 2.00,
        'is_ignored' => true,
    ]);

    foreach (['pending', 'processing', 'review', 'failed'] as $state) {
        $receipt = Receipt::factory()->onCalendar($calendar)->{$state}()->create([
            'store_id' => $lidl->id,
            'purchased_at' => '2026-12-18',
            'currency' => 'RON',
        ]);
        ReceiptLine::factory()->forReceipt($receipt)->create([
            'shopping_item_id' => $milk->id,
            'unit_price' => 0.40,
            'line_total' => 0.40,
        ]);
    }

    // Cross-calendar lines must not leak into summaries.
    $otherReceipt = Receipt::factory()->onCalendar($otherCalendar)->confirmed()->create([
        'purchased_at' => '2026-12-19',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($otherReceipt)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 0.30,
        'line_total' => 0.30,
    ]);
    ReceiptLine::factory()->forReceipt($milkEur)->onCalendar($otherCalendar)->create([
        'shopping_item_id' => $milk->id,
        'unit_price' => 0.20,
        'line_total' => 0.20,
    ]);

    // Bread: latest is RON, older cheaper EUR and ignored RON must not win.
    $breadEur = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $kaufland->id,
        'purchased_at' => '2026-11-05',
        'currency' => 'EUR',
    ]);
    ReceiptLine::factory()->forReceipt($breadEur)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 1.00,
        'line_total' => 1.00,
    ]);

    $breadRon = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-12',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($breadRon)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 4.50,
        'line_total' => 4.50,
    ]);
    ReceiptLine::factory()->forReceipt($breadRon)->create([
        'shopping_item_id' => $bread->id,
        'unit_price' => 2.00,
        'line_total' => 2.00,
        'is_ignored' => true,
    ]);

    // Coffee: unit_price missing falls back to line_total.
    $coffeeReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-13',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($coffeeReceipt)->create([
        'shopping_item_id' => $coffee->id,
        'unit_price' => null,
        'line_total' => 12.50,
    ]);

    // Sugar: both prices null -> no summary.
    ReceiptLine::factory()->forReceipt($coffeeReceipt)->create([
        'shopping_item_id' => $sugar->id,
        'unit_price' => null,
        'line_total' => null,
    ]);

    // Unused: only a non-confirmed line -> no summary.
    $reviewReceipt = Receipt::factory()->onCalendar($calendar)->review()->create([
        'store_id' => $lidl->id,
        'purchased_at' => '2026-12-14',
        'currency' => 'RON',
    ]);
    ReceiptLine::factory()->forReceipt($reviewReceipt)->create([
        'shopping_item_id' => $unused->id,
        'unit_price' => 3.00,
        'line_total' => 3.00,
    ]);

    $summaries = app(ShoppingInsightsService::class)->catalogPriceSummaries($calendar);

    expect($summaries)->toHaveKeys([$milk->id, $bread->id, $coffee->id])
        ->not->toHaveKey($sugar->id)
        ->not->toHaveKey($unused->id)
        ->and($summaries[$milk->id])->toBe([
            'last_price' => 9.0,
            'best_price' => 9.0,
            'best_store_id' => $kaufland->id,
            'best_store_name' => 'Kaufland',
            'currency' => 'EUR',
        ])
        ->and($summaries[$bread->id])->toBe([
            'last_price' => 4.5,
            'best_price' => 4.5,
            'best_store_id' => $lidl->id,
            'best_store_name' => 'Lidl',
            'currency' => 'RON',
        ])
        ->and($summaries[$coffee->id])->toBe([
            'last_price' => 12.5,
            'best_price' => 12.5,
            'best_store_id' => $lidl->id,
            'best_store_name' => 'Lidl',
            'currency' => 'RON',
        ]);
});

test('insights controller rejects requests without a resolved calendar and enforces the item view policy', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);

    $outsider = User::factory()->create();
    $pending = User::factory()->create();
    $calendar->members()->attach($pending, [
        'role' => CalendarUser::ROLE_MEMBER,
        'status' => CalendarUser::STATUS_PENDING,
    ]);

    $controller = app(ShoppingInsightsController::class);

    $this->actingAs($owner);

    // Missing shopping_calendar attribute -> 403.
    $bareRequest = Request::create('/shopping/insights', 'GET');
    $bareRequest->setUserResolver(fn () => $owner);

    $caught = null;
    try {
        $controller->index($bareRequest);
    } catch (HttpException $exception) {
        $caught = $exception;
    }
    expect($caught)->toBeInstanceOf(HttpException::class)
        ->and($caught->getStatusCode())->toBe(403);

    // Non-member cannot read item history for a calendar item -> policy denies.
    $outsiderRequest = Request::create('/shopping/catalog/'.$item->id.'/price-history', 'GET');
    $outsiderRequest->setUserResolver(fn () => $outsider);
    $outsiderRequest->attributes->set('shopping_calendar', $calendar);

    $this->actingAs($outsider);
    expect(fn () => $controller->itemHistory($outsiderRequest, $item))
        ->toThrow(AuthorizationException::class);

    // Pending member is also denied by the policy.
    $this->actingAs($pending);
    expect(fn () => $controller->itemHistory($outsiderRequest, $item))
        ->toThrow(AuthorizationException::class);
});

test('insights index only returns items and summaries for the active calendar', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $ownItem = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Secret']);

    $ownReceipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'purchased_at' => '2026-12-10',
        'currency' => 'RON',
        'total_amount' => 10.00,
    ]);
    ReceiptLine::factory()->forReceipt($ownReceipt)->create([
        'shopping_item_id' => $ownItem->id,
        'unit_price' => 5.00,
        'line_total' => 5.00,
    ]);

    $otherReceipt = Receipt::factory()->onCalendar($otherCalendar)->confirmed()->create([
        'purchased_at' => '2026-12-11',
        'currency' => 'RON',
        'total_amount' => 999.00,
    ]);
    ReceiptLine::factory()->forReceipt($otherReceipt)->create([
        'shopping_item_id' => $otherItem->id,
        'unit_price' => 1.00,
        'line_total' => 1.00,
    ]);

    $this->actingAs($owner);
    $request = Request::create('/shopping/insights', 'GET');
    $request->setUserResolver(fn () => $owner);
    $request->attributes->set('shopping_calendar', $calendar);

    $response = app(ShoppingInsightsController::class)->index($request);
    $reflection = new ReflectionProperty($response, 'props');
    $props = $reflection->getValue($response);

    expect($props['items'])->toHaveCount(1)
        ->and($props['items'][0]['id'])->toBe($ownItem->id)
        ->and($props['items'][0]['price_summary']['last_price'])->toBe(5.0)
        ->and($props['selectedItem'])->toBeNull()
        ->and($props['itemHistory'])->toBeNull()
        ->and($props['monthlySpend']['RON'][0]['total'])->toBe(10.0)
        ->and(array_column($props['monthlySpend']['RON'][0]['stores'], 'name'))->not->toContain('Unknown store');
});
