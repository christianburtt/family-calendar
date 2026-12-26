<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Http\Controllers\ShoppingInsightsController;
use App\Shopping\Http\Controllers\ShoppingReceiptController;
use App\Shopping\Jobs\ProcessShoppingReceipt;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    Storage::fake();
    config()->set('shopping.disk', null);
    config()->set('inertia.testing.ensure_pages_exist', false);
});

test('a household member can upload 1 to 5 receipt files and queue processing', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $files = [
        UploadedFile::fake()->image('page-1.jpg', 800, 1200),
        UploadedFile::fake()->image('page-2.png', 800, 1200),
        UploadedFile::fake()->image('page-3.webp', 800, 1200),
        UploadedFile::fake()->image('page-4.jpg', 800, 1200),
        UploadedFile::fake()->image('page-5.jpg', 800, 1200),
    ];

    $response = $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), [
            'calendar_id' => $calendar->id,
            'files' => $files,
        ]);

    $receipt = Receipt::query()->inCalendar($calendar)->with('files')->firstOrFail();

    $response->assertRedirect(route('shopping.receipts.show', $receipt));

    expect($receipt->status)->toBe(ReceiptStatus::Pending)
        ->and($receipt->uploaded_by_id)->toBe($owner->id)
        ->and($receipt->currency)->toBe('RON')
        ->and($receipt->files)->toHaveCount(5)
        ->and($receipt->files->pluck('page_order')->all())->toBe([1, 2, 3, 4, 5]);

    foreach ($receipt->files as $file) {
        Storage::disk($file->disk)->assertExists($file->path);
    }

    Bus::assertDispatched(ProcessShoppingReceipt::class, fn (ProcessShoppingReceipt $job): bool => $job->receiptId === $receipt->id);
});

test('receipt upload validates file count, mime type, and size limits', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), [])
        ->assertSessionHasErrors('files');

    $tooMany = array_map(
        fn (int $i): UploadedFile => UploadedFile::fake()->image("page-{$i}.jpg"),
        range(1, 6),
    );

    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), ['files' => $tooMany])
        ->assertSessionHasErrors('files');

    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), [
            'files' => [UploadedFile::fake()->create('notes.txt', 10, 'text/plain')],
        ])
        ->assertSessionHasErrors('files.0');

    config()->set('shopping.max_upload_mb', 1);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), [
            'files' => [UploadedFile::fake()->create('huge.pdf', 2048, 'application/pdf')],
        ])
        ->assertSessionHasErrors('files.0');

    Bus::assertNothingDispatched();
});

test('receipt index and show return expected inertia props and flag pending receipts', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);

    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Pâine integrală',
        'is_checked' => false,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->pending()->create([
        'store_id' => $store->id,
        'uploaded_by_id' => $owner->id,
    ]);

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => $item->id,
        'raw_name' => 'LAPTE ZUZU',
        'normalized_name' => 'Lapte Zuzu',
        'is_ignored' => false,
    ]);

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => null,
        'raw_name' => 'PAINE INTEGRALA',
        'normalized_name' => 'Pâine integrală',
        'is_ignored' => false,
    ]);

    $this->actingAs($owner)
        ->get(route('shopping.receipts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Receipts/Index')
            ->where('calendarId', $calendar->id)
            ->where('hasPendingReceipts', true)
            ->where('limits.max_files', 5)
            ->has('receipts', 1)
        );

    $this->actingAs($owner)
        ->get(route('shopping.receipts.show', $receipt))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Receipts/Show')
            ->where('calendarId', $calendar->id)
            ->where('receipt.id', $receipt->id)
            ->where('receipt.revision', (int) $receipt->revision)
            ->where('defaultCurrency', 'RON')
            ->where('matchingActiveListCount', 2)
            ->has('receipt.lines', 2)
            ->has('stores', 1)
            ->has('catalogItems', 1)
        );
});

test('private receipt files and thumbnails enforce calendar scoping, policy, and file-to-receipt ownership', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();
    Storage::put('shopping/'.$calendar->id.'/a/original.jpg', 'image-bytes');
    Storage::put('shopping/'.$calendar->id.'/a/thumb.jpg', 'thumb-bytes');

    $file = ReceiptFile::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'path' => 'shopping/'.$calendar->id.'/a/original.jpg',
        'thumbnail_path' => 'shopping/'.$calendar->id.'/a/thumb.jpg',
        'mime_type' => 'image/jpeg',
    ]);

    $secondReceipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    // Authorised household member can stream both file and thumbnail
    $owner->switchTo($calendar);
    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.show', [$receipt, $file]))
        ->assertOk();

    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.thumbnail', [$receipt, $file]))
        ->assertOk();

    // Mismatched file belonging to a different receipt in the SAME calendar returns 404
    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.show', [$secondReceipt, $file]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.thumbnail', [$secondReceipt, $file]))
        ->assertNotFound();

    // Cross-calendar user gets 404 on show, file, and thumbnail
    $otherOwner->switchTo($otherCalendar);
    $this->actingAs($otherOwner)
        ->get(route('shopping.receipts.show', $receipt))
        ->assertNotFound();

    $this->actingAs($otherOwner)
        ->get(route('shopping.receipts.files.show', [$receipt, $file]))
        ->assertNotFound();

    $this->actingAs($otherOwner)
        ->get(route('shopping.receipts.files.thumbnail', [$receipt, $file]))
        ->assertNotFound();

    // Missing storage objects or absent thumbnails return 404 for an authorised member.
    $missing = ReceiptFile::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'path' => 'shopping/'.$calendar->id.'/a/missing.jpg',
        'thumbnail_path' => null,
    ]);

    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.show', [$receipt, $missing]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->get(route('shopping.receipts.files.thumbnail', [$receipt, $missing]))
        ->assertNotFound();
});

test('duplicate sha256 detection flags identical uploads within the same household only', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $owner->switchTo($calendar);
    $firstUpload = UploadedFile::fake()->image('bon.jpg', 400, 600);
    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), ['files' => [$firstUpload]])
        ->assertRedirect();

    $firstReceipt = Receipt::query()->inCalendar($calendar)->firstOrFail();
    $storedBytes = Storage::get($firstReceipt->files()->firstOrFail()->path);

    // Same bytes uploaded again in same household -> flagged as duplicate
    $duplicateUpload = UploadedFile::fake()->createWithContent('bon-copy.jpg', $storedBytes);
    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), ['files' => [$duplicateUpload]])
        ->assertRedirect();

    $secondReceipt = Receipt::query()->inCalendar($calendar)->where('id', '!=', $firstReceipt->id)->firstOrFail();
    expect($secondReceipt->duplicate_of_id)->toBe($firstReceipt->id);

    // Same bytes uploaded in a different household -> NOT flagged
    $otherOwner->switchTo($otherCalendar);
    $otherUpload = UploadedFile::fake()->createWithContent('bon-other.jpg', $storedBytes);
    $this->actingAs($otherOwner)
        ->post(route('shopping.receipts.store'), ['files' => [$otherUpload]])
        ->assertRedirect();

    $otherReceipt = Receipt::query()->inCalendar($otherCalendar)->firstOrFail();
    expect($otherReceipt->duplicate_of_id)->toBeNull();
});

test('stale-tab calendar_id mismatch returns 404 on store and confirm and foreign ids are rejected', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherCalendar = calendarFor($owner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $foreignStore = Store::factory()->onCalendar($otherCalendar)->create(['name' => 'Foreign Store']);
    $foreignItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Foreign Item']);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.store'), [
            'calendar_id' => $otherCalendar->id,
            'files' => [UploadedFile::fake()->image('bon.jpg')],
        ])
        ->assertNotFound();

    expect(Receipt::query()->inCalendar($calendar)->count())->toBe(1);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.confirm', $receipt), [
            'calendar_id' => $otherCalendar->id,
            'lines' => [
                ['raw_name' => 'LAPTE', 'quantity' => 1],
            ],
        ])
        ->assertNotFound();

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Review);

    // Foreign store_id and shopping_item_id fail validation
    $this->actingAs($owner)
        ->post(route('shopping.receipts.confirm', $receipt), [
            'store_id' => $foreignStore->id,
            'lines' => [
                [
                    'shopping_item_id' => $foreignItem->id,
                    'raw_name' => 'LAPTE',
                    'quantity' => 1,
                ],
            ],
        ])
        ->assertSessionHasErrors(['store_id', 'lines.0.shopping_item_id']);
});

test('confirm, retry, and destroy endpoints manage receipt lifecycle and clean up files', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $listEntry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->failed()->create([
        'ocr_error' => 'Upstream timeout',
    ]);

    Storage::put('shopping/'.$calendar->id.'/x/original.jpg', 'img');
    Storage::put('shopping/'.$calendar->id.'/x/thumb.jpg', 'thumb');
    ReceiptFile::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'path' => 'shopping/'.$calendar->id.'/x/original.jpg',
        'thumbnail_path' => 'shopping/'.$calendar->id.'/x/thumb.jpg',
    ]);

    // Retry resets to pending, clears ocr_error, and dispatches job
    $this->actingAs($owner)
        ->from(route('shopping.receipts.show', $receipt))
        ->post(route('shopping.receipts.retry', $receipt))
        ->assertRedirect(route('shopping.receipts.show', $receipt));

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Pending)
        ->and($receipt->fresh()->ocr_error)->toBeNull();
    Bus::assertDispatched(ProcessShoppingReceipt::class, fn (ProcessShoppingReceipt $job): bool => $job->receiptId === $receipt->id);

    // Confirm updates receipt, learns alias, and checks off list entry
    $this->actingAs($owner)
        ->post(route('shopping.receipts.confirm', $receipt), [
            'calendar_id' => $calendar->id,
            'new_store_name' => 'Lidl',
            'purchased_at' => '2026-12-20',
            'currency' => 'RON',
            'total_amount' => 8.99,
            'lines' => [
                [
                    'shopping_item_id' => $item->id,
                    'raw_name' => 'LAPTE ZUZU 1L',
                    'normalized_name' => 'Lapte Zuzu',
                    'category' => ShoppingCategory::Dairy->value,
                    'quantity' => 1,
                    'unit' => 'l',
                    'unit_price' => 8.99,
                    'line_total' => 8.99,
                    'is_ignored' => false,
                ],
            ],
        ])
        ->assertRedirect(route('shopping.receipts.show', $receipt));

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Confirmed)
        ->and($listEntry->fresh()->is_checked)->toBeTrue()
        ->and(ItemAlias::query()->inCalendar($calendar)->where('folded_text', 'lapte zuzu 1l')->exists())->toBeTrue();

    // Cross-calendar user cannot retry or destroy
    $otherOwner->switchTo($otherCalendar);
    $this->actingAs($otherOwner)
        ->post(route('shopping.receipts.retry', $receipt))
        ->assertNotFound();
    $this->actingAs($otherOwner)
        ->delete(route('shopping.receipts.destroy', $receipt))
        ->assertNotFound();

    // Destroy deletes files from storage and removes the receipt row
    $owner->switchTo($calendar);
    $this->actingAs($owner)
        ->delete(route('shopping.receipts.destroy', $receipt))
        ->assertRedirect(route('shopping.receipts.index'));

    expect(Receipt::find($receipt->id))->toBeNull();
    Storage::assertMissing('shopping/'.$calendar->id.'/x/original.jpg');
    Storage::assertMissing('shopping/'.$calendar->id.'/x/thumb.jpg');
});

test('retry rejects confirmed and processing receipts with 409 without dispatching a job', function () {
    Bus::fake([ProcessShoppingReceipt::class]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $confirmed = Receipt::factory()->onCalendar($calendar)->confirmed()->create();
    $processing = Receipt::factory()->onCalendar($calendar)->processing()->create();

    $this->actingAs($owner)
        ->post(route('shopping.receipts.retry', $confirmed))
        ->assertStatus(409);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.retry', $processing))
        ->assertStatus(409);

    expect($confirmed->fresh()->status)->toBe(ReceiptStatus::Confirmed)
        ->and($processing->fresh()->status)->toBe(ReceiptStatus::Processing);

    Bus::assertNothingDispatched();
});

test('insights routes and catalog price_summary enforce calendar isolation', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);
    $otherItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Ceai']);

    $receipt = Receipt::factory()->onCalendar($calendar)->confirmed()->create([
        'store_id' => $store->id,
        'purchased_at' => '2026-12-18',
        'currency' => 'RON',
        'total_amount' => 35.00,
    ]);

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => $item->id,
        'raw_name' => 'CAFEA 500G',
        'unit_price' => 35.00,
        'line_total' => 35.00,
        'is_ignored' => false,
    ]);

    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->get(route('shopping.insights.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Insights')
            ->has('monthlySpend.RON', 1)
            ->where('items.0.price_summary.best_price', 35)
        );

    $this->actingAs($owner)
        ->getJson(route('shopping.insights.items.show', $item))
        ->assertOk()
        ->assertJsonPath('item.id', $item->id)
        ->assertJsonPath('history.best_price.price', 35);

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Catalog')
            ->where('items.0.price_summary.best_store_name', 'Kaufland')
        );

    // Cross-calendar item history returns 404
    $this->actingAs($owner)
        ->getJson(route('shopping.insights.items.show', $otherItem))
        ->assertNotFound();
});

test('receipt and insights routes are registered behind shopping.enabled with exact names', function () {
    $expected = [
        'shopping.receipts.index' => ['GET', 'shopping/receipts', ShoppingReceiptController::class.'@index'],
        'shopping.receipts.store' => ['POST', 'shopping/receipts', ShoppingReceiptController::class.'@store'],
        'shopping.receipts.show' => ['GET', 'shopping/receipts/{receipt}', ShoppingReceiptController::class.'@show'],
        'shopping.receipts.files.show' => ['GET', 'shopping/receipts/{receipt}/files/{file}', ShoppingReceiptController::class.'@file'],
        'shopping.receipts.files.thumbnail' => ['GET', 'shopping/receipts/{receipt}/files/{file}/thumbnail', ShoppingReceiptController::class.'@thumbnail'],
        'shopping.receipts.confirm' => ['POST', 'shopping/receipts/{receipt}/confirm', ShoppingReceiptController::class.'@confirm'],
        'shopping.receipts.retry' => ['POST', 'shopping/receipts/{receipt}/retry', ShoppingReceiptController::class.'@retry'],
        'shopping.receipts.destroy' => ['DELETE', 'shopping/receipts/{receipt}', ShoppingReceiptController::class.'@destroy'],
        'shopping.insights.index' => ['GET', 'shopping/insights', ShoppingInsightsController::class.'@index'],
        'shopping.insights.items.show' => ['GET', 'shopping/insights/items/{item}', ShoppingInsightsController::class.'@itemHistory'],
    ];

    foreach ($expected as $name => [$method, $uri, $action]) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull()
            ->and($route->methods())->toContain($method)
            ->and($route->uri())->toBe($uri)
            ->and($route->getActionName())->toBe($action)
            ->and($route->gatherMiddleware())->toContain('shopping.enabled');
    }
});

test('receipt and insights routes require authentication and an enabled shopping module', function () {
    $this->get(route('shopping.receipts.index'))->assertRedirect(route('login'));
    $this->get(route('shopping.insights.index'))->assertRedirect(route('login'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, false);
    $owner->switchTo($calendar);

    $this->actingAs($owner)->get(route('shopping.receipts.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('shopping.insights.index'))->assertForbidden();
});

test('receipt index flags pending or processing receipts and clears the flag otherwise', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    Receipt::factory()->onCalendar($calendar)->confirmed()->create();
    Receipt::factory()->onCalendar($calendar)->review()->create();
    Receipt::factory()->onCalendar($calendar)->failed()->create();

    $this->actingAs($owner)
        ->get(route('shopping.receipts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Receipts/Index')
            ->where('hasPendingReceipts', false)
            ->has('receipts', 3)
        );

    Receipt::factory()->onCalendar($calendar)->processing()->create();

    $this->actingAs($owner)
        ->get(route('shopping.receipts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('hasPendingReceipts', true)
            ->has('receipts', 4)
        );
});

test('show matching active list count excludes ignored lines, checked entries, and other calendars', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherCalendar = calendarFor($owner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $coffee = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea']);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => $milk->id,
        'raw_name' => 'LAPTE ZUZU',
        'normalized_name' => 'Lapte Zuzu',
        'is_ignored' => false,
    ]);

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => null,
        'raw_name' => 'PAINE INTEGRALA',
        'normalized_name' => 'Pâine integrală',
        'is_ignored' => false,
    ]);

    ReceiptLine::factory()->onCalendar($calendar)->create([
        'shopping_receipt_id' => $receipt->id,
        'shopping_item_id' => $coffee->id,
        'raw_name' => 'CAFEA',
        'normalized_name' => 'Cafea',
        'is_ignored' => true,
    ]);

    // Counted: one catalog-linked milk entry and one ad-hoc bread entry.
    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $milk->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => null,
        'name' => 'Paine integrala',
        'is_checked' => false,
    ]);

    // Not counted: checked entries, an ignored line's item, and other calendars.
    ShoppingListEntry::factory()->onCalendar($calendar)->checked($owner)->create([
        'shopping_item_id' => $milk->id,
        'name' => 'Lapte',
    ]);

    ShoppingListEntry::factory()->onCalendar($calendar)->checked($owner)->create([
        'shopping_item_id' => null,
        'name' => 'Pâine integrală',
    ]);

    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $coffee->id,
        'name' => 'Cafea',
        'is_checked' => false,
    ]);

    ShoppingListEntry::factory()->onCalendar($otherCalendar)->create([
        'shopping_item_id' => $milk->id,
        'name' => 'Lapte',
        'is_checked' => false,
    ]);

    ShoppingListEntry::factory()->onCalendar($otherCalendar)->create([
        'shopping_item_id' => null,
        'name' => 'Paine integrala',
        'is_checked' => false,
    ]);

    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->get(route('shopping.receipts.show', $receipt))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('shopping/Receipts/Show')
            ->where('matchingActiveListCount', 2)
        );
});

test('confirm returns 404 for another calendar receipt and validates line payloads', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);

    $receipt = Receipt::factory()->onCalendar($calendar)->review()->create();

    $otherOwner->switchTo($otherCalendar);

    $this->actingAs($otherOwner)
        ->post(route('shopping.receipts.confirm', $receipt), [
            'calendar_id' => $otherCalendar->id,
            'lines' => [
                ['raw_name' => 'LAPTE', 'quantity' => 1],
            ],
        ])
        ->assertNotFound();

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Review);

    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.receipts.confirm', $receipt), [
            'calendar_id' => $calendar->id,
            'lines' => [
                [
                    'shopping_item_id' => null,
                    'raw_name' => '',
                    'category' => 'not-a-category',
                    'quantity' => 0,
                ],
            ],
        ])
        ->assertSessionHasErrors(['lines.0.raw_name', 'lines.0.category', 'lines.0.quantity']);

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Review);
});
