<?php

namespace App\Shopping\Extraction;

use Illuminate\Support\Manager;

/**
 * Resolves the configured structured receipt extractor.
 */
class ReceiptExtractorManager extends Manager
{
    /**
     * The default extractor driver name from config.
     */
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('shopping.extractor.driver', 'null');
    }

    /**
     * A no-op extractor for local development and tests.
     */
    public function createNullDriver(): ReceiptExtractor
    {
        return new NullReceiptExtractor;
    }

    /**
     * The Opper JSON-schema chat completion extractor.
     */
    public function createOpperDriver(): ReceiptExtractor
    {
        /** @var array{base_url?: string, api_key?: string|null, model?: string, timeout?: int} $config */
        $config = $this->config->get('shopping.extractor', []);

        return new OpperReceiptExtractor($config);
    }
}
