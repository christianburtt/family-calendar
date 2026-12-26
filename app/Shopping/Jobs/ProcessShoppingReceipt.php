<?php

namespace App\Shopping\Jobs;

use App\Shopping\Enums\ReceiptStatus;
use App\Shopping\Extraction\ExtractedReceipt;
use App\Shopping\Extraction\ReceiptExtractorManager;
use App\Shopping\Models\Receipt;
use App\Shopping\Ocr\ReceiptOcrException;
use App\Shopping\Ocr\ReceiptOcrManager;
use App\Shopping\Services\ReceiptItemMatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs OCR, structured extraction, and item matching for an uploaded receipt.
 *
 * Failures never delete the uploaded receipt files: the receipt moves to
 * `failed` with an error message so the user can retry or enter lines manually.
 */
class ProcessShoppingReceipt implements ShouldQueue
{
    use Queueable;

    /**
     * How many times the queue may try before giving up (includes release() attempts).
     */
    public int $tries = 10;

    /**
     * How many uncaught exceptions may occur before failing permanently.
     */
    public int $maxExceptions = 3;

    /**
     * Back off further on each attempt to avoid hammering an upstream outage.
     *
     * @var list<int>
     */
    public array $backoff = [30, 120, 600];

    /**
     * Allow enough time for multi-photo OCR and extraction.
     */
    public int $timeout = 300;

    public function __construct(public readonly int $receiptId) {}

    /**
     * OCR all receipt files in page order, extract structured lines, and match items.
     */
    public function handle(
        ReceiptOcrManager $ocr,
        ReceiptExtractorManager $extractor,
        ReceiptItemMatcher $matcher,
    ): void {
        $staleThreshold = now()->subSeconds($this->timeout + 60);

        $claimed = Receipt::query()
            ->whereKey($this->receiptId)
            ->where(function ($query) use ($staleThreshold): void {
                $query->where('status', ReceiptStatus::Pending->value)
                    ->orWhere(function ($staleQuery) use ($staleThreshold): void {
                        $staleQuery->where('status', ReceiptStatus::Processing->value)
                            ->where('updated_at', '<=', $staleThreshold);
                    });
            })
            ->update([
                'status' => ReceiptStatus::Processing->value,
                'ocr_error' => null,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            $current = Receipt::query()->find($this->receiptId, ['id', 'status', 'updated_at']);

            if ($current !== null && $current->status === ReceiptStatus::Processing && $this->job !== null && $current->updated_at !== null) {
                $delay = max(5, (int) now()->diffInSeconds($current->updated_at->copy()->addSeconds($this->timeout + 60), false));
                $this->release($delay);
            }

            return;
        }

        try {
            $receipt = Receipt::query()
                ->with('files')
                ->find($this->receiptId);

            if ($receipt === null || $receipt->status === ReceiptStatus::Confirmed) {
                return;
            }

            $pageMarkdowns = [];
            $ocrModel = null;

            try {
                $engine = $ocr->driver();

                foreach ($receipt->files as $file) {
                    $result = $engine->extract($file);

                    $file->forceFill([
                        'ocr_markdown' => $result->markdown !== '' ? $result->markdown : null,
                    ])->save();

                    if (! $result->isEmpty()) {
                        $pageMarkdowns[] = $result->markdown;
                    }

                    $ocrModel = $result->model ?? $ocrModel;
                }
            } catch (ReceiptOcrException $exception) {
                $this->failReceipt($receipt, $exception->getMessage());

                return;
            }

            $fullOcrText = implode("\n\n", $pageMarkdowns);
            $extracted = $this->runExtractor($receipt, $extractor, $fullOcrText);

            DB::transaction(function () use ($receipt, $extracted, $matcher, $fullOcrText, $ocrModel): void {
                $locked = Receipt::query()
                    ->whereKey($receipt->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null || $locked->status === ReceiptStatus::Confirmed) {
                    return;
                }

                if ($extracted !== null) {
                    $this->applyExtraction($locked, $extracted, $matcher);
                }

                $locked->forceFill([
                    'status' => ReceiptStatus::Review,
                    'ocr_text' => $fullOcrText !== '' ? $fullOcrText : null,
                    'ocr_model' => $ocrModel,
                    'ocr_error' => null,
                ])->save();
            });
        } catch (Throwable $exception) {
            Receipt::query()
                ->whereKey($this->receiptId)
                ->where('status', ReceiptStatus::Processing->value)
                ->update([
                    'status' => ReceiptStatus::Pending->value,
                    'updated_at' => now(),
                ]);

            throw $exception;
        }
    }

    /**
     * Mark the receipt as failed after all queue retries are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        $receipt = Receipt::query()->find($this->receiptId);

        if ($receipt === null || $receipt->status === ReceiptStatus::Confirmed) {
            return;
        }

        $this->failReceipt($receipt, $exception?->getMessage() ?? __('The OCR service did not answer.'));
    }

    /**
     * Run the structured extractor, logging and continuing if extraction fails.
     */
    private function runExtractor(
        Receipt $receipt,
        ReceiptExtractorManager $extractor,
        string $fullOcrText,
    ): ?ExtractedReceipt {
        if (trim($fullOcrText) === '') {
            return null;
        }

        try {
            return $extractor->driver()->extract($fullOcrText);
        } catch (Throwable $exception) {
            Log::warning('Shopping receipt extraction threw.', [
                'receipt' => $receipt->id,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Persist extracted header metadata and matched receipt lines.
     */
    private function applyExtraction(
        Receipt $receipt,
        ExtractedReceipt $extracted,
        ReceiptItemMatcher $matcher,
    ): void {
        $matchedStore = $matcher->matchStore($receipt->calendar_id, $extracted->storeName);

        $receipt->forceFill([
            'store_name_raw' => $extracted->storeName ?? $receipt->store_name_raw,
            'store_id' => $receipt->store_id ?? $matchedStore?->id,
            'purchased_at' => $extracted->purchasedAt ?? $receipt->purchased_at,
            'currency' => $extracted->currency,
            'total_amount' => $extracted->totalAmount ?? $receipt->total_amount,
            'extractor_model' => $extracted->model,
        ])->save();

        $receipt->lines()->delete();

        $lineInputs = array_map(
            fn ($line): array => [
                'raw_name' => $line->rawName,
                'normalized_name' => $line->normalizedName,
            ],
            $extracted->lines,
        );

        $matchedItems = $matcher->matchLines($receipt->calendar_id, $lineInputs);

        foreach ($extracted->lines as $index => $line) {
            $receipt->lines()->create([
                'calendar_id' => $receipt->calendar_id,
                'shopping_item_id' => $matchedItems[$index]?->id,
                'line_order' => $index + 1,
                'raw_name' => $line->rawName,
                'normalized_name' => $line->normalizedName,
                'category' => $line->category,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price' => $line->unitPrice,
                'line_total' => $line->lineTotal,
                'is_ignored' => $line->isIgnored,
            ]);
        }
    }

    /**
     * Record why reading failed while preserving all uploaded files.
     */
    private function failReceipt(Receipt $receipt, string $message): void
    {
        DB::transaction(function () use ($receipt, $message): void {
            $locked = Receipt::query()
                ->whereKey($receipt->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status === ReceiptStatus::Confirmed) {
                return;
            }

            $locked->forceFill([
                'status' => ReceiptStatus::Failed,
                'ocr_error' => mb_substr($message, 0, 1000),
            ])->save();
        });
    }
}
