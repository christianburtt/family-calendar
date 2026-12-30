<?php

use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use App\Support\TextFolding;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * @return array<string, array<string, mixed>>
 */
function receiptColumnMap(string $table): array
{
    return collect(Schema::getColumns($table))->keyBy('name')->all();
}

/**
 * @param  list<string>  $columns
 */
function receiptTableHasIndex(string $table, array $columns, bool $unique = false): bool
{
    foreach (Schema::getIndexes($table) as $index) {
        if ($index['columns'] === $columns && (bool) $index['unique'] === $unique) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, mixed>|null
 */
function receiptForeignKey(string $table, string $column): ?array
{
    foreach (Schema::getForeignKeys($table) as $foreignKey) {
        if ($foreignKey['columns'] === [$column]) {
            /** @var array<string, mixed> */
            return $foreignKey;
        }
    }

    return null;
}

test('receipt tables exist with the planned columns and nullability', function () {
    expect(Schema::hasTable('shopping_receipts'))->toBeTrue()
        ->and(Schema::hasTable('shopping_receipt_files'))->toBeTrue()
        ->and(Schema::hasTable('shopping_receipt_lines'))->toBeTrue()
        ->and(Schema::hasTable('shopping_item_aliases'))->toBeTrue();

    $receipts = receiptColumnMap('shopping_receipts');
    expect(array_keys($receipts))->toEqualCanonicalizing([
        'id', 'calendar_id', 'store_id', 'store_name_raw', 'purchased_at', 'currency',
        'total_amount', 'status', 'revision', 'ocr_text', 'ocr_error', 'ocr_model', 'extractor_model',
        'uploaded_by_id', 'confirmed_by_id', 'confirmed_at', 'duplicate_of_id', 'notes',
        'created_at', 'updated_at',
    ]);
    foreach (['store_id', 'store_name_raw', 'purchased_at', 'total_amount', 'ocr_text', 'ocr_error', 'ocr_model', 'extractor_model', 'uploaded_by_id', 'confirmed_by_id', 'confirmed_at', 'duplicate_of_id', 'notes'] as $column) {
        expect($receipts[$column]['nullable'])->toBeTrue("Expected shopping_receipts.{$column} to be nullable");
    }
    foreach (['calendar_id', 'currency', 'status', 'revision'] as $column) {
        expect($receipts[$column]['nullable'])->toBeFalse("Expected shopping_receipts.{$column} to be required");
    }

    $files = receiptColumnMap('shopping_receipt_files');
    expect(array_keys($files))->toEqualCanonicalizing([
        'id', 'calendar_id', 'shopping_receipt_id', 'page_order', 'original_name', 'disk',
        'path', 'mime_type', 'size', 'sha256', 'thumbnail_path', 'ocr_markdown',
        'created_at', 'updated_at',
    ]);
    foreach (['disk', 'thumbnail_path', 'ocr_markdown'] as $column) {
        expect($files[$column]['nullable'])->toBeTrue("Expected shopping_receipt_files.{$column} to be nullable");
    }
    foreach (['calendar_id', 'shopping_receipt_id', 'page_order', 'original_name', 'path', 'mime_type', 'size', 'sha256'] as $column) {
        expect($files[$column]['nullable'])->toBeFalse("Expected shopping_receipt_files.{$column} to be required");
    }

    $lines = receiptColumnMap('shopping_receipt_lines');
    expect(array_keys($lines))->toEqualCanonicalizing([
        'id', 'calendar_id', 'shopping_receipt_id', 'shopping_item_id', 'line_order', 'raw_name',
        'normalized_name', 'category', 'quantity', 'unit', 'unit_price', 'line_total',
        'is_ignored', 'created_at', 'updated_at',
    ]);
    foreach (['shopping_item_id', 'normalized_name', 'unit', 'unit_price', 'line_total'] as $column) {
        expect($lines[$column]['nullable'])->toBeTrue("Expected shopping_receipt_lines.{$column} to be nullable");
    }
    foreach (['calendar_id', 'shopping_receipt_id', 'line_order', 'raw_name', 'category', 'quantity', 'is_ignored'] as $column) {
        expect($lines[$column]['nullable'])->toBeFalse("Expected shopping_receipt_lines.{$column} to be required");
    }

    $aliases = receiptColumnMap('shopping_item_aliases');
    expect(array_keys($aliases))->toEqualCanonicalizing([
        'id', 'calendar_id', 'shopping_item_id', 'raw_text', 'folded_text', 'created_at', 'updated_at',
    ]);
    foreach (['calendar_id', 'shopping_item_id', 'raw_text', 'folded_text'] as $column) {
        expect($aliases[$column]['nullable'])->toBeFalse("Expected shopping_item_aliases.{$column} to be required");
    }
});

test('receipt tables define the planned indexes and unique alias constraint', function () {
    expect(receiptTableHasIndex('shopping_receipts', ['calendar_id', 'status']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipts', ['calendar_id', 'purchased_at']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipts', ['calendar_id', 'store_id']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipt_files', ['calendar_id', 'sha256']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipt_files', ['shopping_receipt_id', 'page_order']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipt_lines', ['shopping_receipt_id', 'line_order']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_receipt_lines', ['calendar_id', 'shopping_item_id']))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_item_aliases', ['calendar_id', 'folded_text'], true))->toBeTrue()
        ->and(receiptTableHasIndex('shopping_item_aliases', ['calendar_id', 'shopping_item_id']))->toBeTrue();
});

test('receipt tables declare the planned foreign key delete behavior', function () {
    expect(receiptForeignKey('shopping_receipts', 'calendar_id'))
        ->toMatchArray(['foreign_table' => 'calendars', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_receipts', 'store_id'))
        ->toMatchArray(['foreign_table' => 'shopping_stores', 'on_delete' => 'set null'])
        ->and(receiptForeignKey('shopping_receipts', 'uploaded_by_id'))
        ->toMatchArray(['foreign_table' => 'users', 'on_delete' => 'set null'])
        ->and(receiptForeignKey('shopping_receipts', 'confirmed_by_id'))
        ->toMatchArray(['foreign_table' => 'users', 'on_delete' => 'set null'])
        ->and(receiptForeignKey('shopping_receipts', 'duplicate_of_id'))
        ->toMatchArray(['foreign_table' => 'shopping_receipts', 'on_delete' => 'set null'])
        ->and(receiptForeignKey('shopping_receipt_files', 'calendar_id'))
        ->toMatchArray(['foreign_table' => 'calendars', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_receipt_files', 'shopping_receipt_id'))
        ->toMatchArray(['foreign_table' => 'shopping_receipts', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_receipt_lines', 'calendar_id'))
        ->toMatchArray(['foreign_table' => 'calendars', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_receipt_lines', 'shopping_receipt_id'))
        ->toMatchArray(['foreign_table' => 'shopping_receipts', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_receipt_lines', 'shopping_item_id'))
        ->toMatchArray(['foreign_table' => 'shopping_items', 'on_delete' => 'set null'])
        ->and(receiptForeignKey('shopping_item_aliases', 'calendar_id'))
        ->toMatchArray(['foreign_table' => 'calendars', 'on_delete' => 'cascade'])
        ->and(receiptForeignKey('shopping_item_aliases', 'shopping_item_id'))
        ->toMatchArray(['foreign_table' => 'shopping_items', 'on_delete' => 'cascade']);
});

test('deleting a receipt removes its files and lines', function () {
    $calendar = calendarFor(User::factory()->create());
    $receipt = Receipt::factory()->onCalendar($calendar)->create();
    $files = ReceiptFile::factory()->forReceipt($receipt)->count(2)->create();
    $lines = ReceiptLine::factory()->forReceipt($receipt)->count(2)->create();

    $receipt->delete();

    expect(ReceiptFile::query()->whereIn('id', $files->pluck('id'))->count())->toBe(0)
        ->and(ReceiptLine::query()->whereIn('id', $lines->pluck('id'))->count())->toBe(0);
});

test('deleting a calendar removes its receipts, files, lines and aliases', function () {
    $calendar = calendarFor(User::factory()->create());
    $item = ShoppingItem::factory()->onCalendar($calendar)->create();
    $receipt = Receipt::factory()->onCalendar($calendar)->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create();
    $line = ReceiptLine::factory()->forReceipt($receipt)->create(['shopping_item_id' => $item->id]);
    $alias = ItemAlias::factory()->forItem($item)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);

    $calendar->delete();

    expect(Receipt::find($receipt->id))->toBeNull()
        ->and(ReceiptFile::find($file->id))->toBeNull()
        ->and(ReceiptLine::find($line->id))->toBeNull()
        ->and(ItemAlias::find($alias->id))->toBeNull();
});

test('deleting stores, users, catalog items or an original receipt nullifies references', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $confirmer = User::factory()->create();
    $store = Store::factory()->onCalendar($calendar)->create();
    $item = ShoppingItem::factory()->onCalendar($calendar)->create();

    $original = Receipt::factory()->onCalendar($calendar)->create([
        'store_id' => $store->id,
        'uploaded_by_id' => $owner->id,
        'confirmed_by_id' => $confirmer->id,
    ]);
    $duplicate = Receipt::factory()->onCalendar($calendar)->create([
        'duplicate_of_id' => $original->id,
    ]);
    $line = ReceiptLine::factory()->forReceipt($original)->create(['shopping_item_id' => $item->id]);
    $alias = ItemAlias::factory()->forItem($item)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);

    $store->delete();
    expect($original->fresh()->store_id)->toBeNull();

    $owner->delete();
    expect($original->fresh()->uploaded_by_id)->toBeNull();

    $confirmer->delete();
    expect($original->fresh()->confirmed_by_id)->toBeNull();

    $item->delete();
    expect(ItemAlias::find($alias->id))->toBeNull()
        ->and($line->fresh()->shopping_item_id)->toBeNull();

    $original->delete();
    expect($duplicate->fresh()->duplicate_of_id)->toBeNull();
});

test('receipt status enum defines the planned lifecycle helpers', function () {
    expect(array_map(fn (ReceiptStatus $status): string => $status->value, ReceiptStatus::cases()))
        ->toBe(['pending', 'processing', 'review', 'confirmed', 'failed']);

    foreach (ReceiptStatus::cases() as $status) {
        $busy = in_array($status, [ReceiptStatus::Pending, ReceiptStatus::Processing], true);

        expect($status->isBusy())->toBe($busy)
            ->and($status->isSettled())->toBe(! $busy);
    }
});

test('receipts default to pending and cast status, dates and amounts', function () {
    $calendar = calendarFor(User::factory()->create());

    $receipt = Receipt::create(['calendar_id' => $calendar->id]);
    $receipt->refresh();

    expect($receipt->status)->toBe(ReceiptStatus::Pending)
        ->and($receipt->currency)->toBe('RON')
        ->and($receipt->total_amount)->toBeNull()
        ->and($receipt->purchased_at)->toBeNull();

    $receipt->update([
        'status' => ReceiptStatus::Confirmed,
        'purchased_at' => '2026-12-01',
        'total_amount' => 123.45,
    ]);
    $receipt->refresh();

    expect($receipt->status)->toBe(ReceiptStatus::Confirmed)
        ->and($receipt->purchased_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($receipt->purchased_at->toDateString())->toBe('2026-12-01')
        ->and($receipt->total_amount)->toBe('123.45');
});

test('receipt lines default to quantity 1, other category and three-decimal quantities', function () {
    $calendar = calendarFor(User::factory()->create());
    $receipt = Receipt::factory()->onCalendar($calendar)->create();

    $line = ReceiptLine::create([
        'calendar_id' => $calendar->id,
        'shopping_receipt_id' => $receipt->id,
        'raw_name' => 'ROSII ROMANESTI KG',
    ]);
    $line->refresh();

    expect($line->category)->toBe(ShoppingCategory::Other)
        ->and($line->quantity)->toBe('1.000')
        ->and($line->is_ignored)->toBeFalse()
        ->and($line->line_order)->toBe(0);

    $line->update([
        'quantity' => 1.375,
        'unit_price' => 9.99,
        'is_ignored' => true,
    ]);
    $line->refresh();

    expect($line->quantity)->toBe('1.375')
        ->and($line->unit_price)->toBe('9.99')
        ->and($line->is_ignored)->toBeTrue();
});

test('receipt file storage resolves the default disk when disk is null and honours a named disk', function () {
    Storage::fake('receipts');

    $calendar = calendarFor(User::factory()->create());
    $receipt = Receipt::factory()->onCalendar($calendar)->create();

    $defaultFile = ReceiptFile::factory()->forReceipt($receipt)->create([
        'disk' => null,
        'mime_type' => 'image/jpeg',
        'path' => 'shopping/default/photo.jpg',
    ]);
    $namedFile = ReceiptFile::factory()->forReceipt($receipt)->create([
        'disk' => 'receipts',
        'mime_type' => 'application/pdf',
        'path' => 'shopping/named/document.pdf',
    ]);

    $defaultFile->storage()->put('qa-default.txt', 'bytes');
    $namedFile->storage()->put('qa-named.txt', 'bytes');

    expect(Storage::disk('local')->exists('qa-default.txt'))->toBeTrue()
        ->and(Storage::disk('receipts')->exists('qa-default.txt'))->toBeFalse()
        ->and(Storage::disk('receipts')->exists('qa-named.txt'))->toBeTrue()
        ->and(Storage::disk('local')->exists('qa-named.txt'))->toBeFalse()
        ->and($defaultFile->isPdf())->toBeFalse()
        ->and($namedFile->isPdf())->toBeTrue();
});

test('receipt models expose relationships, ordering and calendar scopes', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);

    $store = Store::factory()->onCalendar($calendarA)->create();
    $item = ShoppingItem::factory()->onCalendar($calendarA)->create();
    $confirmer = User::factory()->create();

    $original = Receipt::factory()->onCalendar($calendarA)->confirmed()->create([
        'confirmed_by_id' => $confirmer->id,
        'store_id' => $store->id,
        'uploaded_by_id' => $ownerA->id,
    ]);
    $duplicate = Receipt::factory()->onCalendar($calendarA)->create([
        'duplicate_of_id' => $original->id,
    ]);
    $otherReceipt = Receipt::factory()->onCalendar($calendarB)->create();

    $secondPage = ReceiptFile::factory()->forReceipt($original)->create([
        'page_order' => 2,
        'original_name' => 'second.jpg',
    ]);
    $firstPage = ReceiptFile::factory()->forReceipt($original)->create([
        'page_order' => 1,
        'original_name' => 'first.jpg',
    ]);

    $secondLine = ReceiptLine::factory()->forReceipt($original)->create([
        'line_order' => 2,
        'raw_name' => 'Second',
        'shopping_item_id' => $item->id,
    ]);
    $firstLine = ReceiptLine::factory()->forReceipt($original)->create([
        'line_order' => 1,
        'raw_name' => 'First',
    ]);

    $alias = ItemAlias::factory()->forItem($item)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);

    expect($original->calendar->is($calendarA))->toBeTrue()
        ->and($original->store->is($store))->toBeTrue()
        ->and($original->uploader->is($ownerA))->toBeTrue()
        ->and($original->confirmer->is($confirmer))->toBeTrue()
        ->and($duplicate->duplicateOf->is($original))->toBeTrue()
        ->and($original->files->pluck('original_name')->all())->toBe(['first.jpg', 'second.jpg'])
        ->and($original->lines->pluck('raw_name')->all())->toBe(['First', 'Second'])
        ->and($firstPage->receipt->is($original))->toBeTrue()
        ->and($firstPage->calendar->is($calendarA))->toBeTrue()
        ->and($firstLine->receipt->is($original))->toBeTrue()
        ->and($secondLine->item->is($item))->toBeTrue()
        ->and($secondLine->calendar->is($calendarA))->toBeTrue()
        ->and($alias->item->is($item))->toBeTrue()
        ->and($alias->calendar->is($calendarA))->toBeTrue()
        ->and($store->receipts->pluck('id')->all())->toBe([$original->id])
        ->and($item->aliases->pluck('id')->all())->toBe([$alias->id])
        ->and($item->receiptLines->pluck('id')->all())->toBe([$secondLine->id]);

    expect(Receipt::query()->inCalendar($calendarA)->pluck('id')->all())
        ->toEqualCanonicalizing([$original->id, $duplicate->id])
        ->and(Receipt::query()->inCalendar($calendarA->id)->count())->toBe(2)
        ->and(Receipt::query()->inCalendar($calendarB)->pluck('id')->all())->toBe([$otherReceipt->id])
        ->and(ReceiptFile::query()->inCalendar($calendarA)->count())->toBe(2)
        ->and(ReceiptLine::query()->inCalendar($calendarA)->count())->toBe(2)
        ->and(ItemAlias::query()->inCalendar($calendarA)->count())->toBe(1)
        ->and(ItemAlias::query()->inCalendar($calendarB)->count())->toBe(0);
});

test('alias folded text is synced from raw text on create and update', function () {
    $calendar = calendarFor(User::factory()->create());
    $item = ShoppingItem::factory()->onCalendar($calendar)->create();

    $alias = ItemAlias::create([
        'calendar_id' => $calendar->id,
        'shopping_item_id' => $item->id,
        'raw_text' => '  LAPTE   ZUZU 3.5% 1L  ',
        'folded_text' => 'stale value',
    ]);

    expect($alias->folded_text)->toBe('lapte zuzu 3.5% 1l')
        ->and(ItemAlias::find($alias->id)?->folded_text)->toBe('lapte zuzu 3.5% 1l');

    $alias->update(['raw_text' => 'Ouă Bio ȘI Țelină']);

    expect($alias->fresh()?->folded_text)->toBe('oua bio si telina');

    $factoryAlias = ItemAlias::factory()->forItem($item)->create(['raw_text' => 'PÂINE ALBĂ']);

    expect($factoryAlias->folded_text)->toBe(TextFolding::fold('PÂINE ALBĂ'))
        ->and($factoryAlias->folded_text)->toBe('paine alba');
});

test('aliases are unique by folded text within a calendar only', function () {
    $owner = User::factory()->create();
    $calendarA = calendarFor($owner);
    $calendarB = calendarFor($owner);
    $itemA = ShoppingItem::factory()->onCalendar($calendarA)->create();
    $itemB = ShoppingItem::factory()->onCalendar($calendarB)->create();

    ItemAlias::factory()->forItem($itemA)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);

    expect(fn () => ItemAlias::factory()->forItem($itemA)->create(['raw_text' => 'lapte zuzu 3.5% 1l']))
        ->toThrow(QueryException::class);

    $otherCalendarAlias = ItemAlias::factory()->forItem($itemB)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);
    $differentAlias = ItemAlias::factory()->forItem($itemA)->create(['raw_text' => 'PAINE NEAGRA 500G']);

    expect($otherCalendarAlias->folded_text)->toBe('lapte zuzu 3.5% 1l')
        ->and($differentAlias->folded_text)->toBe('paine neagra 500g');
});

test('shopping config defines storage, upload, currency and Opper driver defaults', function () {
    expect(config('shopping.disk'))->toBeNull()
        ->and(config('shopping.max_upload_mb'))->toBe(25)
        ->and(config('shopping.max_files_per_receipt'))->toBe(5)
        ->and(config('shopping.default_currency'))->toBe('RON')
        ->and(config('shopping.accepted_mime_types'))->toEqualCanonicalizing([
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/heic',
            'image/heif',
            'image/webp',
        ])
        ->and(config('shopping.ocr.driver'))->toBe('null')
        ->and(config('shopping.extractor.driver'))->toBe('null')
        ->and(config('shopping.ocr.timeout'))->toBe(120)
        ->and(config('shopping.extractor.timeout'))->toBe(120)
        ->and(config('shopping.ocr.base_url'))->toBeString()->not->toBeEmpty()
        ->and(config('shopping.ocr.model'))->toBeString()->not->toBeEmpty()
        ->and(config('shopping.extractor.base_url'))->toBeString()->not->toBeEmpty()
        ->and(config('shopping.extractor.model'))->toBeString()->not->toBeEmpty()
        ->and(array_key_exists('api_key', config('shopping.ocr')))->toBeTrue()
        ->and(array_key_exists('api_key', config('shopping.extractor')))->toBeTrue();
});

test('receipt factories create valid records and align calendars through helper states', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);

    $pending = Receipt::factory()->onCalendar($calendar)->pending()->create();
    $processing = Receipt::factory()->onCalendar($calendar)->processing()->create();
    $review = Receipt::factory()->onCalendar($calendar)->review()->create();
    $confirmed = Receipt::factory()->onCalendar($calendar)->confirmed()->create();
    $failed = Receipt::factory()->onCalendar($calendar)->failed()->create();

    expect($pending->status)->toBe(ReceiptStatus::Pending)
        ->and($processing->status)->toBe(ReceiptStatus::Processing)
        ->and($review->status)->toBe(ReceiptStatus::Review)
        ->and($confirmed->status)->toBe(ReceiptStatus::Confirmed)
        ->and($confirmed->confirmed_at)->not->toBeNull()
        ->and($confirmed->confirmed_by_id)->not->toBeNull()
        ->and($failed->status)->toBe(ReceiptStatus::Failed)
        ->and($failed->ocr_error)->not->toBeEmpty();

    $item = ShoppingItem::factory()->onCalendar($calendar)->create();
    $file = ReceiptFile::factory()->forReceipt($review)->create();
    $line = ReceiptLine::factory()->forReceipt($review)->create();
    $alias = ItemAlias::factory()->forItem($item)->create();

    expect($file->calendar_id)->toBe($calendar->id)
        ->and($file->shopping_receipt_id)->toBe($review->id)
        ->and($file->disk)->toBeNull()
        ->and($line->calendar_id)->toBe($calendar->id)
        ->and($line->shopping_receipt_id)->toBe($review->id)
        ->and($alias->calendar_id)->toBe($calendar->id)
        ->and($alias->shopping_item_id)->toBe($item->id)
        ->and($alias->folded_text)->toBe(TextFolding::fold($alias->raw_text));
});
