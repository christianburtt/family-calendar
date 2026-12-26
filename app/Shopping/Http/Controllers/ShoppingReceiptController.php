<?php

namespace App\Shopping\Http\Controllers;

use App\Models\Calendar;
use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Http\Controllers\Concerns\ShoppingController;
use App\Shopping\Http\Requests\ConfirmReceiptRequest;
use App\Shopping\Http\Requests\StoreReceiptRequest;
use App\Shopping\Jobs\ProcessShoppingReceipt;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Services\ConfirmShoppingReceipt;
use App\Shopping\Services\ReceiptStorage;
use App\Support\TextFolding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manages receipt uploads, review, confirmation, retries, and private file streaming.
 */
class ShoppingReceiptController extends ShoppingController
{
    /**
     * List the household's uploaded receipts and upload limits.
     */
    public function index(Request $request): Response
    {
        $calendar = $this->calendar($request);

        $receipts = Receipt::query()
            ->inCalendar($calendar)
            ->with(['store:id,name,color', 'uploader:id,name'])
            ->withCount(['files', 'lines'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Receipt $receipt): array => [
                'id' => $receipt->id,
                'store_id' => $receipt->store_id,
                'store' => $receipt->store ? [
                    'id' => $receipt->store->id,
                    'name' => $receipt->store->name,
                    'color' => $receipt->store->color,
                ] : null,
                'store_name_raw' => $receipt->store_name_raw,
                'purchased_at' => $receipt->purchased_at?->toDateString(),
                'currency' => $receipt->currency,
                'total_amount' => $receipt->total_amount !== null ? (float) $receipt->total_amount : null,
                'status' => $receipt->status->value,
                'ocr_error' => $receipt->ocr_error,
                'is_duplicate' => $receipt->duplicate_of_id !== null,
                'duplicate_of_id' => $receipt->duplicate_of_id,
                'files_count' => $receipt->files_count,
                'lines_count' => $receipt->lines_count,
                'uploaded_by' => $receipt->uploader?->name,
                'confirmed_at' => $receipt->confirmed_at?->toIso8601String(),
                'created_at' => $receipt->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $hasPendingReceipts = collect($receipts)->contains(
            fn (array $receipt): bool => in_array(
                $receipt['status'],
                [ReceiptStatus::Pending->value, ReceiptStatus::Processing->value],
                true,
            ),
        );

        return Inertia::render('shopping/Receipts/Index', [
            'calendarId' => $calendar->id,
            'receipts' => $receipts,
            'limits' => [
                'max_mb' => (int) config('shopping.max_upload_mb', 25),
                'max_files' => (int) config('shopping.max_files_per_receipt', 5),
                'accept' => implode(',', (array) config('shopping.accepted_mime_types', [])),
            ],
            'hasPendingReceipts' => $hasPendingReceipts,
        ]);
    }

    /**
     * Store 1-5 uploaded receipt files and queue OCR + extraction.
     */
    public function store(StoreReceiptRequest $request, ReceiptStorage $storage): RedirectResponse
    {
        $calendar = $this->calendar($request);

        $receipt = Receipt::create([
            'calendar_id' => $calendar->id,
            'currency' => strtoupper((string) config('shopping.default_currency', 'RON')),
            'status' => ReceiptStatus::Pending,
            'uploaded_by_id' => $request->user()->id,
        ]);

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('files', []));
        $storage->store($receipt, $files);

        ProcessShoppingReceipt::dispatch($receipt->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Receipt uploaded. Reading it now.'),
        ]);

        return redirect()->route('shopping.receipts.show', $receipt);
    }

    /**
     * Show a receipt's photos, extracted lines, and matching controls for review.
     */
    public function show(Request $request, Receipt $receipt): Response
    {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('view', $receipt);

        $calendar = $this->calendar($request);

        $receipt->load([
            'store:id,name,color',
            'uploader:id,name',
            'confirmer:id,name',
            'duplicateOf:id,purchased_at,created_at,store_name_raw',
            'files',
            'lines.item:id,name',
        ]);

        $stores = Store::query()
            ->inCalendar($calendar)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'color' => $store->color,
            ]);

        $catalogItems = ShoppingItem::query()
            ->inCalendar($calendar)
            ->orderBy('name')
            ->get()
            ->map(fn (ShoppingItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'search_text' => $item->search_text,
                'category' => $item->category->value,
                'default_unit' => $item->default_unit,
            ]);

        return Inertia::render('shopping/Receipts/Show', [
            'calendarId' => $calendar->id,
            'receipt' => [
                'id' => $receipt->id,
                'store_id' => $receipt->store_id,
                'store' => $receipt->store ? [
                    'id' => $receipt->store->id,
                    'name' => $receipt->store->name,
                    'color' => $receipt->store->color,
                ] : null,
                'store_name_raw' => $receipt->store_name_raw,
                'purchased_at' => $receipt->purchased_at?->toDateString(),
                'currency' => $receipt->currency,
                'total_amount' => $receipt->total_amount !== null ? (float) $receipt->total_amount : null,
                'status' => $receipt->status->value,
                'ocr_text' => $receipt->ocr_text,
                'ocr_error' => $receipt->ocr_error,
                'ocr_model' => $receipt->ocr_model,
                'extractor_model' => $receipt->extractor_model,
                'notes' => $receipt->notes,
                'uploaded_by' => $receipt->uploader?->name,
                'confirmed_by' => $receipt->confirmer?->name,
                'confirmed_at' => $receipt->confirmed_at?->toIso8601String(),
                'created_at' => $receipt->created_at?->toIso8601String(),
                'revision' => (int) $receipt->revision,
                'is_duplicate' => $receipt->duplicate_of_id !== null,
                'duplicate_of' => $receipt->duplicateOf ? [
                    'id' => $receipt->duplicateOf->id,
                    'purchased_at' => $receipt->duplicateOf->purchased_at?->toDateString(),
                    'created_at' => $receipt->duplicateOf->created_at?->toIso8601String(),
                    'store_name_raw' => $receipt->duplicateOf->store_name_raw,
                ] : null,
                'files' => $receipt->files->map(fn (ReceiptFile $file): array => [
                    'id' => $file->id,
                    'page_order' => $file->page_order,
                    'original_name' => $file->original_name,
                    'mime_type' => $file->mime_type,
                    'is_pdf' => $file->isPdf(),
                    'size' => $file->size,
                    'has_thumbnail' => $file->thumbnail_path !== null,
                    'ocr_markdown' => $file->ocr_markdown,
                ])->values()->all(),
                'lines' => $receipt->lines->map(fn (ReceiptLine $line): array => [
                    'id' => $line->id,
                    'shopping_item_id' => $line->shopping_item_id,
                    'line_order' => $line->line_order,
                    'raw_name' => $line->raw_name,
                    'normalized_name' => $line->normalized_name,
                    'category' => $line->category->value,
                    'quantity' => (float) $line->quantity,
                    'unit' => $line->unit,
                    'unit_price' => $line->unit_price !== null ? (float) $line->unit_price : null,
                    'line_total' => $line->line_total !== null ? (float) $line->line_total : null,
                    'is_ignored' => $line->is_ignored,
                ])->values()->all(),
            ],
            'stores' => $stores,
            'catalogItems' => $catalogItems,
            'categories' => array_map(
                fn (ShoppingCategory $category): array => ['value' => $category->value, 'label' => $category->label()],
                ShoppingCategory::cases(),
            ),
            'defaultCurrency' => (string) config('shopping.default_currency', 'RON'),
            'matchingActiveListCount' => $this->countMatchingActiveListEntries($calendar, $receipt),
        ]);
    }

    /**
     * Stream an original receipt file inline behind calendar and policy checks.
     */
    public function file(Request $request, Receipt $receipt, ReceiptFile $file): StreamedResponse
    {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('view', $receipt);
        abort_unless($file->shopping_receipt_id === $receipt->id, 404);
        abort_unless($file->storage()->exists($file->path), 404);

        return $file->storage()->response(
            $file->path,
            $file->original_name,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * Serve the generated thumbnail for a receipt file, if available.
     */
    public function thumbnail(Request $request, Receipt $receipt, ReceiptFile $file): StreamedResponse
    {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('view', $receipt);
        abort_unless($file->shopping_receipt_id === $receipt->id, 404);
        abort_if($file->thumbnail_path === null, 404);
        abort_unless($file->storage()->exists($file->thumbnail_path), 404);

        return $file->storage()->response(
            $file->thumbnail_path,
            null,
            ['Cache-Control' => 'private, max-age=3600'],
        );
    }

    /**
     * Confirm (or update) a reviewed receipt, persisting aliases and checking off list items.
     */
    public function confirm(
        ConfirmReceiptRequest $request,
        Receipt $receipt,
        ConfirmShoppingReceipt $confirm,
    ): RedirectResponse {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('update', $receipt);

        $wasConfirmed = $receipt->status === ReceiptStatus::Confirmed;
        $checkedCount = $confirm->handle($receipt, $request->user(), $request->validated());

        if ($wasConfirmed) {
            $message = __('Receipt updated.');
        } elseif ($checkedCount === 1) {
            $message = __('Receipt confirmed. 1 item checked off your shopping list.');
        } elseif ($checkedCount > 1) {
            $message = __('Receipt confirmed. :count items checked off your shopping list.', ['count' => $checkedCount]);
        } else {
            $message = __('Receipt confirmed.');
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $message,
        ]);

        return redirect()->route('shopping.receipts.show', $receipt);
    }

    /**
     * Reset a receipt to pending and re-run OCR + structured extraction.
     */
    public function retry(Request $request, Receipt $receipt): RedirectResponse
    {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('update', $receipt);

        $claimed = Receipt::query()
            ->whereKey($receipt->id)
            ->where('calendar_id', $this->calendar($request)->id)
            ->whereNotIn('status', [ReceiptStatus::Confirmed->value, ReceiptStatus::Processing->value])
            ->update([
                'status' => ReceiptStatus::Pending->value,
                'ocr_error' => null,
                'updated_at' => now(),
            ]);

        abort_if($claimed === 0, 409, __('Confirmed or currently processing receipts cannot be retried.'));

        ProcessShoppingReceipt::dispatch($receipt->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Reading the receipt again.'),
        ]);

        return back();
    }

    /**
     * Delete a receipt and remove its stored files and thumbnails.
     */
    public function destroy(Request $request, Receipt $receipt, ReceiptStorage $storage): RedirectResponse
    {
        $this->ensureInCalendar($request, $receipt);
        Gate::authorize('delete', $receipt);

        $storage->delete($receipt);
        $receipt->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Receipt deleted.'),
        ]);

        return redirect()->route('shopping.receipts.index');
    }

    /**
     * Count unchecked active shopping list entries that currently match this receipt's lines.
     */
    private function countMatchingActiveListEntries(Calendar $calendar, Receipt $receipt): int
    {
        $matchedItemIds = [];
        $foldedNames = [];

        foreach ($receipt->lines as $line) {
            if ($line->is_ignored) {
                continue;
            }

            if ($line->shopping_item_id !== null) {
                $matchedItemIds[$line->shopping_item_id] = true;
            }

            $foldedNormalized = TextFolding::fold($line->normalized_name);
            if ($foldedNormalized !== '') {
                $foldedNames[$foldedNormalized] = true;
            }

            $foldedRaw = TextFolding::fold($line->raw_name);
            if ($foldedRaw !== '') {
                $foldedNames[$foldedRaw] = true;
            }
        }

        if ($matchedItemIds === [] && $foldedNames === []) {
            return 0;
        }

        $entries = ShoppingListEntry::query()
            ->inCalendar($calendar)
            ->where('is_checked', false)
            ->get(['id', 'shopping_item_id', 'name']);

        return $entries->filter(function (ShoppingListEntry $entry) use ($matchedItemIds, $foldedNames): bool {
            if ($entry->shopping_item_id !== null) {
                return isset($matchedItemIds[$entry->shopping_item_id]);
            }

            return isset($foldedNames[TextFolding::fold($entry->name)]);
        })->count();
    }
}
