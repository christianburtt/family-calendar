<?php

namespace Tests\Support;

use App\Shopping\Models\ReceiptFile;
use App\Shopping\Ocr\ReceiptOcrEngine;
use App\Shopping\Ocr\ReceiptOcrException;
use App\Shopping\Ocr\ReceiptOcrResult;

/**
 * Fake receipt OCR engine for tests, returning deterministic per-file markdown.
 */
class FakeReceiptOcrEngine implements ReceiptOcrEngine
{
    /**
     * @var array<int, string>
     */
    private array $responses = [];

    private bool $shouldFail = false;

    private string $failureReason = 'The OCR service is unavailable.';

    /**
     * @var array<int, string>
     */
    private array $failures = [];

    public int $calls = 0;

    /**
     * Return the given markdown for a specific receipt file.
     */
    public function willReturnText(ReceiptFile $file, string $markdown): static
    {
        $this->responses[$file->id] = $markdown;

        return $this;
    }

    /**
     * Fail on the next OCR call.
     */
    public function willFail(string $reason = 'The OCR service is unavailable.'): static
    {
        $this->shouldFail = true;
        $this->failureReason = $reason;

        return $this;
    }

    /**
     * Fail only when OCR reads this specific receipt file.
     */
    public function willFailOn(ReceiptFile $file, string $reason = 'The OCR service is unavailable.'): static
    {
        $this->failures[$file->id] = $reason;

        return $this;
    }

    public function extract(ReceiptFile $file): ReceiptOcrResult
    {
        $this->calls++;

        if ($this->shouldFail || isset($this->failures[$file->id])) {
            throw ReceiptOcrException::requestFailed($this->failures[$file->id] ?? $this->failureReason);
        }

        return new ReceiptOcrResult(
            markdown: $this->responses[$file->id] ?? '',
            model: 'fake-receipt-ocr',
        );
    }
}
