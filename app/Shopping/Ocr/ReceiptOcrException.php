<?php

namespace App\Shopping\Ocr;

use RuntimeException;

/**
 * Raised when reading a receipt file via OCR fails.
 */
class ReceiptOcrException extends RuntimeException
{
    /**
     * The OCR service could not be reached, or refused the request.
     */
    public static function requestFailed(string $reason): self
    {
        return new self(__('The OCR service could not read this receipt: :reason', ['reason' => $reason]));
    }

    /**
     * The OCR service answered, but with something that could not be understood.
     */
    public static function unreadableResponse(): self
    {
        return new self(__('The OCR service answered with something that could not be understood.'));
    }

    /**
     * The file itself is in a shape the engine cannot take.
     */
    public static function unsupportedFile(string $mimeType): self
    {
        return new self(__('This file type (:type) cannot be read automatically.', ['type' => $mimeType]));
    }
}
