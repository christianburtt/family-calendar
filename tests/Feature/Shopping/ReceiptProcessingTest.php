<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Extraction\ExtractedReceipt;
use App\Shopping\Extraction\ExtractedReceiptLine;
use App\Shopping\Extraction\OpperReceiptExtractor;
use App\Shopping\Extraction\ReceiptExtractorManager;
use App\Shopping\Jobs\ProcessShoppingReceipt;
use App\Shopping\Models\ItemAlias;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use App\Shopping\Ocr\OpperReceiptOcrEngine;
use App\Shopping\Ocr\ReceiptOcrException;
use App\Shopping\Ocr\ReceiptOcrManager;
use App\Shopping\Ocr\ReceiptOcrResult;
use App\Shopping\Services\ReceiptItemMatcher;
use App\Shopping\Services\ReceiptStorage;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeReceiptExtractor;
use Tests\Support\FakeReceiptOcrEngine;

test('receipt storage stores multiple files, computes sha256, flags same-calendar duplicates, and deletes files', function () {
    Storage::fake();

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $storage = app(ReceiptStorage::class);

    $firstReceipt = Receipt::factory()->onCalendar($calendar)->pending()->create();
    $storedFirst = $storage->store($firstReceipt, [
        UploadedFile::fake()->image('page-1.jpg', 800, 1200),
        UploadedFile::fake()->image('page-2.png', 800, 1200),
    ]);

    $storedFirstBytes = Storage::get($storedFirst[0]->path);

    expect($storedFirst)->toHaveCount(2)
        ->and($storedFirst[0]->page_order)->toBe(1)
        ->and($storedFirst[1]->page_order)->toBe(2)
        ->and($storedFirst[0]->disk)->toBeNull()
        ->and($storedFirst[0]->path)->toStartWith('shopping/'.$calendar->id.'/')
        ->and($storedFirst[0]->mime_type)->toBe('image/jpeg')
        ->and($storedFirst[0]->sha256)->toHaveLength(64)
        ->and($storedFirst[0]->sha256)->toBe(hash('sha256', $storedFirstBytes))
        ->and($firstReceipt->fresh()->duplicate_of_id)->toBeNull();

    Storage::assertExists($storedFirst[0]->path);
    Storage::assertExists($storedFirst[1]->path);

    // Same file uploaded to another calendar is NOT flagged as a duplicate.
    $otherReceipt = Receipt::factory()->onCalendar($otherCalendar)->pending()->create();
    $storage->store($otherReceipt, [
        UploadedFile::fake()->createWithContent('same.jpg', (string) Storage::get($storedFirst[0]->path)),
    ]);
    expect($otherReceipt->fresh()->duplicate_of_id)->toBeNull();

    // Same file uploaded again in the same calendar IS flagged as a duplicate.
    $duplicateReceipt = Receipt::factory()->onCalendar($calendar)->pending()->create();
    $storage->store($duplicateReceipt, [
        UploadedFile::fake()->createWithContent('dup.jpg', (string) Storage::get($storedFirst[0]->path)),
    ]);
    expect($duplicateReceipt->fresh()->duplicate_of_id)->toBe($firstReceipt->id);

    $storage->delete($firstReceipt);
    Storage::assertMissing($storedFirst[0]->path);
    Storage::assertMissing($storedFirst[1]->path);
});

test('receipt storage normalises HEIC photos through the shared ImageNormaliser and stores a jpeg with thumbnail', function () {
    Storage::fake();
    config(['shopping.disk' => null]);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $receipt = Receipt::factory()->onCalendar($calendar)->pending()->create();

    $stored = app(ReceiptStorage::class)->store($receipt, [fakeHeicReceiptUpload('iphone-receipt.heic')]);

    expect($stored)->toHaveCount(1);

    $file = $stored[0];
    $storedBytes = Storage::get($file->path);

    expect($file->disk)->toBeNull()
        ->and($file->original_name)->toBe('iphone-receipt.heic')
        ->and($file->path)->toEndWith('/original.jpg')
        ->and($file->mime_type)->toBe('image/jpeg')
        ->and($file->sha256)->toBe(hash('sha256', $storedBytes))
        ->and($file->thumbnail_path)->not->toBeNull()
        ->and(substr($storedBytes, 0, 3))->toBe("\xFF\xD8\xFF");

    Storage::assertExists($file->path);
    Storage::assertExists($file->thumbnail_path);
});

test('receipt storage deletes files and thumbnails and tolerates already missing files', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();

    $file = ReceiptFile::factory()->forReceipt($receipt)->create([
        'path' => 'shopping/'.$receipt->calendar_id.'/x/original.jpg',
        'thumbnail_path' => 'shopping/'.$receipt->calendar_id.'/x/thumb.jpg',
    ]);
    Storage::put($file->path, 'original-bytes');
    Storage::put($file->thumbnail_path, 'thumbnail-bytes');

    $missing = ReceiptFile::factory()->forReceipt($receipt)->create([
        'page_order' => 2,
        'path' => 'shopping/'.$receipt->calendar_id.'/y/original.jpg',
        'thumbnail_path' => 'shopping/'.$receipt->calendar_id.'/y/thumb.jpg',
    ]);

    app(ReceiptStorage::class)->delete($receipt);

    Storage::assertMissing($file->path);
    Storage::assertMissing($file->thumbnail_path);
    Storage::assertMissing($missing->path);
    Storage::assertMissing($missing->thumbnail_path);
});

test('process shopping receipt job OCRs pages in order, extracts lines, matches store and aliases, and moves to review', function () {
    Storage::fake();

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $eggs = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Ouă']);

    ItemAlias::factory()->onCalendar($calendar)->forItem($milk)->create([
        'raw_text' => 'LAPTE ZUZU 3.5% 1L',
    ]);

    $receipt = Receipt::factory()->onCalendar($calendar)->pending()->create([
        'store_id' => null,
        'store_name_raw' => null,
        'total_amount' => null,
    ]);

    // Created out of order on purpose: processing must follow page_order.
    $file2 = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 2]);
    $file1 = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    $fakeOcr = new FakeReceiptOcrEngine;
    $fakeOcr->willReturnText($file1, "KAUFLAND ROMANIA\nLAPTE ZUZU 3.5% 1L 8.99");
    $fakeOcr->willReturnText($file2, "OUA 10 BUC 12.50\nGARANTIE SGR 0.50");

    $fakeExtractor = new FakeReceiptExtractor;
    $fakeExtractor->willReturn(new ExtractedReceipt(
        storeName: 'KAUFLAND ROMANIA SCS',
        purchasedAt: '2026-12-20',
        currency: 'RON',
        totalAmount: 21.99,
        lines: [
            new ExtractedReceiptLine(
                rawName: 'LAPTE ZUZU 3.5% 1L',
                normalizedName: 'Lapte Zuzu 3.5% 1L',
                category: ShoppingCategory::Dairy,
                quantity: 1,
                unit: 'l',
                unitPrice: 8.99,
                lineTotal: 8.99,
                isIgnored: false,
            ),
            new ExtractedReceiptLine(
                rawName: 'OUA',
                normalizedName: 'Ouă',
                category: ShoppingCategory::Dairy,
                quantity: 1,
                unit: 'buc',
                unitPrice: 12.50,
                lineTotal: 12.50,
                isIgnored: false,
            ),
            new ExtractedReceiptLine(
                rawName: 'GARANTIE SGR',
                normalizedName: 'Garanție SGR',
                category: ShoppingCategory::Other,
                quantity: 1,
                unit: 'buc',
                unitPrice: 0.50,
                lineTotal: 0.50,
                isIgnored: true,
            ),
        ],
        model: 'fake-extractor',
    ));

    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    $extractorManager = app(ReceiptExtractorManager::class);
    $extractorManager->extend('null', fn () => $fakeExtractor);
    $this->app->instance(ReceiptExtractorManager::class, $extractorManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh(['files', 'lines']);

    expect($fresh->status)->toBe(ReceiptStatus::Review)
        ->and($fresh->store_id)->toBe($store->id)
        ->and($fresh->store_name_raw)->toBe('KAUFLAND ROMANIA SCS')
        ->and($fresh->purchased_at?->toDateString())->toBe('2026-12-20')
        ->and((float) $fresh->total_amount)->toBe(21.99)
        ->and($fresh->ocr_model)->toBe('fake-receipt-ocr')
        ->and($fresh->extractor_model)->toBe('fake-extractor')
        ->and($fresh->ocr_text)->toBe("KAUFLAND ROMANIA\nLAPTE ZUZU 3.5% 1L 8.99\n\nOUA 10 BUC 12.50\nGARANTIE SGR 0.50")
        ->and($fresh->files[0]->id)->toBe($file1->id)
        ->and($fresh->files[0]->ocr_markdown)->toContain('LAPTE ZUZU')
        ->and($fresh->files[1]->id)->toBe($file2->id)
        ->and($fresh->files[1]->ocr_markdown)->toContain('GARANTIE SGR')
        ->and($fakeOcr->calls)->toBe(2)
        ->and($fresh->lines)->toHaveCount(3)
        ->and($fresh->lines[0]->shopping_item_id)->toBe($milk->id)
        ->and($fresh->lines[1]->shopping_item_id)->toBe($eggs->id)
        ->and($fresh->lines[2]->is_ignored)->toBeTrue();
});

test('process shopping receipt moves to review under null driver even with empty OCR', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    $fakeExtractor = new FakeReceiptExtractor;
    $extractorManager = app(ReceiptExtractorManager::class);
    $extractorManager->extend('null', fn () => $fakeExtractor);
    $this->app->instance(ReceiptExtractorManager::class, $extractorManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh(['files']);
    expect($fresh->status)->toBe(ReceiptStatus::Review)
        ->and($fresh->ocr_text)->toBeNull()
        ->and($fresh->ocr_error)->toBeNull()
        ->and($fresh->files[0]->ocr_markdown)->toBeNull()
        ->and($fakeExtractor->calls)->toBe(0)
        ->and($file->fresh()->ocr_markdown)->toBeNull();
});

test('process shopping receipt marks receipt failed with ocr_error without deleting files when OCR fails', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);
    Storage::put($file->path, 'receipt-bytes');

    $fakeOcr = (new FakeReceiptOcrEngine)->willFail('upstream timeout');
    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh('files');
    expect($fresh->status)->toBe(ReceiptStatus::Failed)
        ->and($fresh->ocr_error)->toContain('upstream timeout')
        ->and($fresh->files)->toHaveCount(1);

    Storage::assertExists($file->path);
});

test('process shopping receipt keeps receipt in review when the extractor throws', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);
    Storage::put($file->path, 'receipt-bytes');

    $fakeOcr = (new FakeReceiptOcrEngine)->willReturnText($file, "KAUFLAND ROMANIA\nLAPTE 5.00");
    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    $fakeExtractor = (new FakeReceiptExtractor)->willThrow();
    $extractorManager = app(ReceiptExtractorManager::class);
    $extractorManager->extend('null', fn () => $fakeExtractor);
    $this->app->instance(ReceiptExtractorManager::class, $extractorManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh(['files', 'lines']);
    expect($fresh->status)->toBe(ReceiptStatus::Review)
        ->and($fresh->ocr_error)->toBeNull()
        ->and($fresh->ocr_text)->toContain('LAPTE 5.00')
        ->and($fresh->ocr_model)->toBe('fake-receipt-ocr')
        ->and($fresh->lines)->toHaveCount(0)
        ->and($fresh->files)->toHaveCount(1)
        ->and($fresh->files[0]->ocr_markdown)->toContain('LAPTE 5.00');

    Storage::assertExists($file->path);
});

test('process shopping receipt marks failed when a later page fails OCR without losing files or earlier text', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();
    $file1 = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);
    $file2 = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 2]);
    Storage::put($file1->path, 'page-1-bytes');
    Storage::put($file2->path, 'page-2-bytes');

    $fakeOcr = (new FakeReceiptOcrEngine)
        ->willReturnText($file1, 'PAGE ONE TEXT')
        ->willFailOn($file2, 'page two unreadable');

    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh(['files']);
    expect($fresh->status)->toBe(ReceiptStatus::Failed)
        ->and($fresh->ocr_error)->toContain('page two unreadable')
        ->and($fresh->files)->toHaveCount(2)
        ->and($fresh->files->firstWhere('id', $file1->id)->ocr_markdown)->toBe('PAGE ONE TEXT')
        ->and($fresh->files->firstWhere('id', $file2->id)->ocr_markdown)->toBeNull();

    Storage::assertExists($file1->path);
    Storage::assertExists($file2->path);
});

test('process shopping receipt failed handler records the failure and keeps files', function () {
    Storage::fake();

    $receipt = Receipt::factory()->processing()->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);
    Storage::put($file->path, 'receipt-bytes');

    (new ProcessShoppingReceipt($receipt->id))->failed(new RuntimeException('worker timed out'));

    $fresh = $receipt->fresh(['files']);
    expect($fresh->status)->toBe(ReceiptStatus::Failed)
        ->and($fresh->ocr_error)->toContain('worker timed out')
        ->and($fresh->files)->toHaveCount(1);

    Storage::assertExists($file->path);
});

test('receipt item matcher matches stores by exact folded name or longest contained name within the calendar', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $mega = Store::factory()->onCalendar($calendar)->create(['name' => 'Mega']);
    $megaImage = Store::factory()->onCalendar($calendar)->create(['name' => 'Mega Image']);
    Store::factory()->onCalendar($otherCalendar)->create(['name' => 'Kaufland']);

    $matcher = app(ReceiptItemMatcher::class);

    expect($matcher->matchStore($calendar->id, 'MEGA IMAGE BUCURESTI')?->id)->toBe($megaImage->id)
        ->and($matcher->matchStore($calendar->id, 'mega')?->id)->toBe($mega->id)
        ->and($matcher->matchStore($calendar->id, 'KAUFLAND ROMANIA'))->toBeNull()
        ->and($matcher->matchStore($calendar->id, ''))->toBeNull()
        ->and($matcher->matchStore($calendar->id, null))->toBeNull();
});

test('receipt item matcher resolves calendar aliases before folded catalog names in line order', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $otherCalendar = calendarFor($owner);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte']);
    $milkZuzu = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Lapte Zuzu']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Pâine']);
    $eggs = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Ouă']);
    $coffee = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Cafea']);

    ItemAlias::factory()->onCalendar($calendar)->forItem($milk)->create(['raw_text' => 'LAPTE ZUZU 3.5% 1L']);
    ItemAlias::factory()->onCalendar($calendar)->forItem($bread)->create(['raw_text' => 'PAINE']);
    ItemAlias::factory()->onCalendar($otherCalendar)->forItem($coffee)->create(['raw_text' => 'CAFEA']);

    $matcher = app(ReceiptItemMatcher::class);

    $matched = $matcher->matchLines($calendar->id, [
        ['raw_name' => 'LAPTE ZUZU 3.5% 1L', 'normalized_name' => 'Lapte Zuzu'],
        ['raw_name' => 'PAINE ALBA', 'normalized_name' => 'Pâine'],
        ['raw_name' => 'OUA', 'normalized_name' => 'Ouă'],
        ['raw_name' => 'CAFEA', 'normalized_name' => null],
        ['raw_name' => 'NECUNOSCUT', 'normalized_name' => null],
    ]);

    expect(array_map(fn (?ShoppingItem $item): ?int => $item?->id, $matched))->toBe([
        $milk->id,
        $bread->id,
        $eggs->id,
        null,
        null,
    ])->and($matcher->matchLine($calendar->id, 'PAINE ALBA', 'Pâine')?->id)->toBe($bread->id);
});

test('opper receipt ocr engine and extractor parse Opper API responses', function () {
    Storage::fake();

    $file = ReceiptFile::factory()->create([
        'original_name' => 'bon.jpg',
        'path' => 'shopping/1/test/original.jpg',
    ]);
    Storage::put($file->path, 'fake-jpeg-bytes');

    Http::fake([
        'https://api.opper.ai/ocr' => Http::response([
            'model' => 'mistral/mistral-ocr-latest',
            'pages' => [
                ['markdown' => "LIDL DISCOUNT\nPAINE NEAGRA 4.50 LEI"],
            ],
        ]),
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'store_name' => 'LIDL DISCOUNT',
                        'purchased_at' => '2026-12-19',
                        'currency' => 'LEI',
                        'total_amount' => 4.50,
                        'lines' => [[
                            'raw_name' => 'PAINE NEAGRA',
                            'normalized_name' => 'Pâine neagră',
                            'category' => 'bakery',
                            'quantity' => 1,
                            'unit' => 'buc',
                            'unit_price' => 4.50,
                            'line_total' => 4.50,
                            'is_ignored' => false,
                        ]],
                    ]),
                ],
            ]],
        ]),
    ]);

    $ocrResult = (new OpperReceiptOcrEngine([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'mistral/mistral-ocr-latest',
        'timeout' => 30,
    ]))->extract($file);

    $extracted = (new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]))->extract($ocrResult->markdown);

    expect($ocrResult->markdown)->toContain('LIDL DISCOUNT')
        ->and($extracted)->not->toBeNull()
        ->and($extracted->storeName)->toBe('LIDL DISCOUNT')
        ->and($extracted->currency)->toBe('RON')
        ->and($extracted->lines)->toHaveCount(1)
        ->and($extracted->lines[0]->category)->toBe(ShoppingCategory::Bakery);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opper.ai/ocr'
        && $request['model'] === 'mistral/mistral-ocr-latest'
        && $request['document']['type'] === 'base64'
        && $request['document']['content'] === base64_encode('fake-jpeg-bytes')
        && $request['document']['document_name'] === 'bon.jpg'
        && $request->hasHeader('Authorization', 'Bearer test-key'));

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opper.ai/compat/chat/completions'
        && $request['model'] === 'deepseek-v4.1-flash'
        && $request['response_format']['type'] === 'json_schema'
        && $request['response_format']['json_schema']['name'] === 'shopping_receipt');
});

test('opper receipt ocr engine reports missing files without calling Opper', function () {
    Storage::fake();
    Http::fake();

    $engine = new OpperReceiptOcrEngine([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'mistral/mistral-ocr-latest',
        'timeout' => 30,
    ]);

    $file = ReceiptFile::factory()->create([
        'original_name' => 'gone.jpg',
        'path' => 'shopping/1/gone/original.jpg',
    ]);

    expect(fn () => $engine->extract($file))->toThrow(ReceiptOcrException::class, 'missing');
    Http::assertNothingSent();
});

test('opper receipt ocr engine reports refused requests and unreadable payloads', function () {
    Storage::fake();

    $engine = new OpperReceiptOcrEngine([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'mistral/mistral-ocr-latest',
        'timeout' => 30,
    ]);

    $file = ReceiptFile::factory()->create([
        'original_name' => 'bon.jpg',
        'path' => 'shopping/1/bon/original.jpg',
    ]);
    Storage::put($file->path, 'fake-jpeg-bytes');

    Http::fake([
        'https://api.opper.ai/ocr' => Http::sequence()
            ->push(['error' => ['message' => 'File too large']], 413)
            ->push(['model' => 'mistral/mistral-ocr-latest'], 200),
    ]);

    expect(fn () => $engine->extract($file))->toThrow(ReceiptOcrException::class, 'File too large');
    expect(fn () => $engine->extract($file))->toThrow(ReceiptOcrException::class);
});

test('opper receipt extractor returns null for empty markdown without calling Opper', function () {
    Http::fake();

    $extractor = new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    expect($extractor->extract("  \n "))->toBeNull();
    Http::assertNothingSent();
});

test('opper receipt extractor returns null on API failure', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response(['error' => ['message' => 'boom']], 500),
    ]);

    $extractor = new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    expect($extractor->extract('SOME RECEIPT'))->toBeNull();
});

test('opper receipt extractor maps malformed fields safely', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'store_name' => '  ',
                        'purchased_at' => '2026-02-30',
                        'currency' => 'lei',
                        'total_amount' => '4,50',
                        'lines' => [
                            ['raw_name' => ''],
                            'not-an-array',
                            [
                                'raw_name' => 'LAPTE',
                                'normalized_name' => 'Lapte',
                                'category' => 'not-a-category',
                                'quantity' => 0,
                                'unit' => 'l',
                                'unit_price' => '8,99',
                                'line_total' => 8.99,
                                'is_ignored' => true,
                            ],
                        ],
                    ]),
                ],
            ]],
        ]),
    ]);

    $extractor = new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    $extracted = $extractor->extract('SOME RECEIPT');

    expect($extracted)->not->toBeNull()
        ->and($extracted->storeName)->toBeNull()
        ->and($extracted->purchasedAt)->toBeNull()
        ->and($extracted->currency)->toBe('RON')
        ->and($extracted->totalAmount)->toBe(4.5)
        ->and($extracted->lines)->toHaveCount(1)
        ->and($extracted->lines[0]->rawName)->toBe('LAPTE')
        ->and($extracted->lines[0]->category)->toBe(ShoppingCategory::Other)
        ->and($extracted->lines[0]->quantity)->toBe(1.0)
        ->and($extracted->lines[0]->unitPrice)->toBe(8.99)
        ->and($extracted->lines[0]->lineTotal)->toBe(8.99)
        ->and($extracted->lines[0]->isIgnored)->toBeTrue()
        ->and($extracted->model)->toBe('deepseek-v4.1-flash');
});

function fakeHeicReceiptUpload(string $name = 'photo.heic'): UploadedFile
{
    $bytes = base64_decode(
        'AAAAJGZ0eXBoZWljAAAAAG1pZjFNaVBybWlhZk1pSEJoZWljAAABhm1ldGEAAAAAAAAAIWhkbHIAAAAAAAAAAHBpY3QAAAAAAAAAAAAAAAAAAAAAJGRpbmYAAAAcZHJlZgAAAAAAAAABAAAADHVybCAAAAABAAAADnBpdG0AAAAAAAEAAAAjaWluZgAAAAAAAQAAABVpbmZlAgAAAAABAABodmMxAAAAAOZpcHJwAAAAxWlwY28AAAATY29scm5jbHgAAgACAAaAAAAADGNsbGkAywBAAAAAFGlzcGUAAAAAAAAAKAAAACgAAAAJaXJvdAAAAAAQcGl4aQAAAAADCAgIAAAAcWh2Y0MBA3AAAACwAAAAAAAe8AD8/fj4AAALA6AAAQAXQAEMAf//A3AAAAMAsAAAAwAAAwAecCShAAEAI0IBAQNwAAADALAAAAMAAAMAHqAUIEHB7G4h7kWVTcCAgYAgogABAAlEAcBhcshAUyQAAAAZaXBtYQAAAAAAAAABAAEGgQIDBYaEAAAAHmlsb2MAAAAARAAAAQABAAAAAQAAAboAAAAwAAAAAW1kYXQAAAAAAAAAQAAAACwoAa+i+kaBfP/92s//9uX7L9AKT7Da0T5EyPviX3/+mUT+n/0+bgcJmptUfg=='
    );

    $path = tempnam(sys_get_temp_dir(), 'shopping-heic-').'.heic';
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, 'image/heic', null, true);
}

test('process shopping receipt does not overwrite an already-confirmed receipt', function () {
    Storage::fake();

    $receipt = Receipt::factory()->confirmed()->create([
        'store_name_raw' => 'CONFIRMED STORE',
        'total_amount' => 99.99,
    ]);
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);
    $receipt->lines()->create([
        'calendar_id' => $receipt->calendar_id,
        'line_order' => 1,
        'raw_name' => 'CONFIRMED ITEM',
        'category' => ShoppingCategory::Pantry,
        'quantity' => 1,
        'line_total' => 99.99,
        'is_ignored' => false,
    ]);

    $fakeOcr = (new FakeReceiptOcrEngine)->willReturnText($file, 'NEW OCR TEXT');
    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh('lines');
    expect($fakeOcr->calls)->toBe(0)
        ->and($fresh->status)->toBe(ReceiptStatus::Confirmed)
        ->and($fresh->store_name_raw)->toBe('CONFIRMED STORE')
        ->and($fresh->lines)->toHaveCount(1)
        ->and($fresh->lines[0]->raw_name)->toBe('CONFIRMED ITEM');
});

test('process shopping receipt does not overwrite a receipt confirmed mid-flight', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create([
        'store_name_raw' => 'ORIGINAL',
    ]);
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    // Confirm the receipt while OCR is running.
    $midFlightOcr = new class($receipt, $file) extends FakeReceiptOcrEngine
    {
        public function __construct(
            private readonly Receipt $receipt,
            private readonly ReceiptFile $file,
        ) {}

        public function extract(ReceiptFile $file): ReceiptOcrResult
        {
            $this->receipt->forceFill([
                'status' => ReceiptStatus::Confirmed,
                'confirmed_at' => now(),
            ])->save();

            $this->receipt->lines()->create([
                'calendar_id' => $this->receipt->calendar_id,
                'line_order' => 1,
                'raw_name' => 'MANUALLY CONFIRMED LINE',
                'category' => ShoppingCategory::Dairy,
                'quantity' => 1,
                'is_ignored' => false,
            ]);

            return new ReceiptOcrResult(markdown: 'LATE OCR', model: 'fake');
        }
    };

    $fakeExtractor = (new FakeReceiptExtractor)->willReturn(new ExtractedReceipt(
        storeName: 'LATE STORE',
        purchasedAt: '2026-12-25',
        currency: 'RON',
        totalAmount: 10.00,
        lines: [
            new ExtractedReceiptLine(
                rawName: 'LATE ITEM',
                normalizedName: 'Late Item',
                category: ShoppingCategory::Other,
                quantity: 1,
                unit: null,
                unitPrice: 10.00,
                lineTotal: 10.00,
            ),
        ],
    ));

    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $midFlightOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    $extractorManager = app(ReceiptExtractorManager::class);
    $extractorManager->extend('null', fn () => $fakeExtractor);
    $this->app->instance(ReceiptExtractorManager::class, $extractorManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    $fresh = $receipt->fresh('lines');
    expect($fresh->status)->toBe(ReceiptStatus::Confirmed)
        ->and($fresh->store_name_raw)->toBe('ORIGINAL')
        ->and($fresh->lines)->toHaveCount(1)
        ->and($fresh->lines[0]->raw_name)->toBe('MANUALLY CONFIRMED LINE');
});

test('process shopping receipt skips receipts already claimed for processing', function () {
    Storage::fake();

    $receipt = Receipt::factory()->processing()->create([
        'store_name_raw' => 'IN FLIGHT',
    ]);
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    $fakeOcr = (new FakeReceiptOcrEngine)->willReturnText($file, 'SHOULD NOT RUN');
    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    expect($fakeOcr->calls)->toBe(0)
        ->and($receipt->fresh()->status)->toBe(ReceiptStatus::Processing)
        ->and($receipt->fresh()->store_name_raw)->toBe('IN FLIGHT');
});

test('process shopping receipt releases claim back to pending on unexpected exception and recovers stale processing claims', function () {
    Storage::fake();

    $receipt = Receipt::factory()->pending()->create();
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    // 1. Unexpected RuntimeException after claim releases status back to Pending so retry works.
    $crashingOcr = new class extends FakeReceiptOcrEngine
    {
        public function extract(ReceiptFile $file): ReceiptOcrResult
        {
            throw new RuntimeException('Unexpected worker crash');
        }
    };

    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $crashingOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    expect(fn () => (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    ))->toThrow(RuntimeException::class, 'Unexpected worker crash');

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Pending);

    // Retry with a healthy OCR engine succeeds and moves to Review.
    $healthyOcr = (new FakeReceiptOcrEngine)->willReturnText($file, 'RECOVERED TEXT');
    $ocrManager->forgetDrivers();
    $ocrManager->extend('null', fn () => $healthyOcr);

    (new ProcessShoppingReceipt($receipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Review)
        ->and($receipt->fresh()->ocr_text)->toBe('RECOVERED TEXT');

    // 2. An expired Processing receipt (worker died/OOM) IS recoverable by a new job.
    $staleReceipt = Receipt::factory()->processing()->create([
        'updated_at' => now()->subMinutes(15),
    ]);
    $staleFile = ReceiptFile::factory()->forReceipt($staleReceipt)->create(['page_order' => 1]);
    $healthyOcr->willReturnText($staleFile, 'STALE RECOVERED');

    (new ProcessShoppingReceipt($staleReceipt->id))->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    expect($staleReceipt->fresh()->status)->toBe(ReceiptStatus::Review)
        ->and($staleReceipt->fresh()->ocr_text)->toBe('STALE RECOVERED');
});

test('process shopping receipt releases redelivered job until processing claim expires', function () {
    Storage::fake();

    $receipt = Receipt::factory()->processing()->create([
        'updated_at' => now()->subSeconds(90),
    ]);
    $file = ReceiptFile::factory()->forReceipt($receipt)->create(['page_order' => 1]);

    $fakeOcr = (new FakeReceiptOcrEngine)->willReturnText($file, 'SHOULD NOT RUN');
    $ocrManager = app(ReceiptOcrManager::class);
    $ocrManager->extend('null', fn () => $fakeOcr);
    $this->app->instance(ReceiptOcrManager::class, $ocrManager);

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('isDeleted')->andReturn(false);
    $queueJob->shouldReceive('isReleased')->andReturn(false);
    $queueJob->shouldReceive('release')
        ->once()
        ->with(Mockery::on(fn (int $delay): bool => $delay >= 260 && $delay <= 275));

    $job = new ProcessShoppingReceipt($receipt->id);
    $job->setJob($queueJob);

    $job->handle(
        app(ReceiptOcrManager::class),
        app(ReceiptExtractorManager::class),
        app(ReceiptItemMatcher::class),
    );

    expect($fakeOcr->calls)->toBe(0)
        ->and($receipt->fresh()->status)->toBe(ReceiptStatus::Processing);
});

test('opper receipt extractor parses markdown-fenced JSON and logs invalid JSON responses', function () {
    $fencedJson = "```json\n".json_encode([
        'store_name' => 'MEGA IMAGE',
        'purchased_at' => '2026-12-21',
        'currency' => 'RON',
        'total_amount' => 14.50,
        'lines' => [[
            'raw_name' => 'IAURT GRECESC',
            'normalized_name' => 'Iaurt grecesc',
            'category' => 'dairy',
            'quantity' => 2,
            'unit' => 'buc',
            'unit_price' => 7.25,
            'line_total' => 14.50,
            'is_ignored' => false,
        ]],
    ])."\n```";

    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::sequence()
            ->push([
                'choices' => [[
                    'message' => ['content' => $fencedJson],
                ]],
            ])
            ->push([
                'choices' => [[
                    'message' => ['content' => 'not valid json at all'],
                ]],
            ]),
    ]);

    Log::spy();

    $extractor = new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    $parsed = $extractor->extract("MEGA IMAGE\nIAURT GRECESC 14.50");

    expect($parsed)->not->toBeNull()
        ->and($parsed->storeName)->toBe('MEGA IMAGE')
        ->and($parsed->purchasedAt)->toBe('2026-12-21')
        ->and($parsed->lines)->toHaveCount(1)
        ->and($parsed->lines[0]->rawName)->toBe('IAURT GRECESC');

    $invalid = $extractor->extract("MEGA IMAGE\nBROKEN");

    expect($invalid)->toBeNull();

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Opper chat completion returned invalid JSON.', Mockery::on(
            fn (array $context): bool => ($context['schema'] ?? null) === 'shopping_receipt'
                && ($context['content'] ?? null) === 'not valid json at all',
        ));
});

test('opper receipt extractor sends max_tokens 16384 and logs warning when finish_reason is length with empty content', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'finish_reason' => 'length',
                'message' => ['content' => ''],
            ]],
        ]),
    ]);

    Log::spy();

    $extractor = new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 120,
    ]);

    $result = $extractor->extract("KAUFLAND\nLAPTE 5.00");

    expect($result)->toBeNull();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opper.ai/compat/chat/completions'
        && ($request['max_tokens'] ?? null) === 16384);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Opper chat completion truncated or empty.', Mockery::on(
            fn (array $context): bool => ($context['schema'] ?? null) === 'shopping_receipt'
                && ($context['finish_reason'] ?? null) === 'length'
                && ($context['model'] ?? null) === 'deepseek-v4.1-flash',
        ));
});

test('opper receipt extractor maps empty strings and zero total_amount to null', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'store_name' => '',
                        'purchased_at' => '',
                        'currency' => 'RON',
                        'total_amount' => 0,
                        'lines' => [[
                            'raw_name' => 'PAINE',
                            'normalized_name' => 'Pâine',
                            'category' => 'bakery',
                            'quantity' => 1,
                            'unit' => '',
                            'unit_price' => 4.5,
                            'line_total' => 4.5,
                            'is_ignored' => false,
                        ]],
                    ]),
                ],
            ]],
        ]),
    ]);

    $extracted = (new OpperReceiptExtractor([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 120,
    ]))->extract('PAINE 4.50');

    expect($extracted)->not->toBeNull()
        ->and($extracted->storeName)->toBeNull()
        ->and($extracted->purchasedAt)->toBeNull()
        ->and($extracted->totalAmount)->toBeNull()
        ->and($extracted->lines)->toHaveCount(1)
        ->and($extracted->lines[0]->unit)->toBeNull();
});
