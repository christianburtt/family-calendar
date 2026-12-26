<?php

namespace App\Shopping\Ocr;

use Illuminate\Support\Manager;

/**
 * Resolves the configured receipt OCR engine.
 */
class ReceiptOcrManager extends Manager
{
    /**
     * The default OCR driver name from config.
     */
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('shopping.ocr.driver', 'null');
    }

    /**
     * A no-op engine for local development and tests.
     */
    public function createNullDriver(): ReceiptOcrEngine
    {
        return new NullReceiptOcrEngine;
    }

    /**
     * The Opper gateway OCR engine.
     */
    public function createOpperDriver(): ReceiptOcrEngine
    {
        /** @var array{base_url?: string, api_key?: string|null, model?: string, timeout?: int} $config */
        $config = $this->config->get('shopping.ocr', []);

        return new OpperReceiptOcrEngine($config);
    }
}
