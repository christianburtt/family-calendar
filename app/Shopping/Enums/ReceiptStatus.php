<?php

namespace App\Shopping\Enums;

/**
 * Processing lifecycle of an uploaded shopping receipt.
 */
enum ReceiptStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Review = 'review';
    case Confirmed = 'confirmed';
    case Failed = 'failed';

    /**
     * Whether the receipt is waiting on the queue or being processed right now.
     */
    public function isBusy(): bool
    {
        return $this === self::Pending || $this === self::Processing;
    }

    /**
     * Whether automated processing has finished (successfully, confirmed, or failed).
     */
    public function isSettled(): bool
    {
        return ! $this->isBusy();
    }
}
