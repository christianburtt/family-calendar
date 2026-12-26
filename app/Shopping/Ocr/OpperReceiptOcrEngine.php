<?php

namespace App\Shopping\Ocr;

use App\Shopping\Models\ReceiptFile;
use App\Support\Opper\OpperClient;
use RuntimeException;

/**
 * Reads receipt files through the Opper OCR gateway.
 */
class OpperReceiptOcrEngine implements ReceiptOcrEngine
{
    /**
     * @param  array{base_url?: string, api_key?: string|null, model?: string, timeout?: int}  $config
     */
    public function __construct(private readonly array $config) {}

    /**
     * Send the stored receipt file to Opper and return its extracted markdown.
     */
    public function extract(ReceiptFile $file): ReceiptOcrResult
    {
        $disk = $file->storage();

        if (! $disk->exists($file->path)) {
            throw ReceiptOcrException::requestFailed(__('the stored file is missing'));
        }

        $client = OpperClient::fromConfig($this->config);

        try {
            $payload = $client->ocr(
                bytes: (string) $disk->get($file->path),
                documentName: $file->original_name,
            );
        } catch (RuntimeException $e) {
            throw ReceiptOcrException::requestFailed($e->getMessage());
        }

        $pages = $payload['pages'] ?? null;

        if (! is_array($pages)) {
            throw ReceiptOcrException::unreadableResponse();
        }

        $chunks = [];

        foreach ($pages as $page) {
            if (! is_array($page)) {
                continue;
            }

            $markdown = trim((string) ($page['markdown'] ?? ''));

            if ($markdown !== '') {
                $chunks[] = $markdown;
            }
        }

        $model = is_string($payload['model'] ?? null)
            ? $payload['model']
            : ($this->config['model'] ?? null);

        return new ReceiptOcrResult(
            markdown: implode("\n\n", $chunks),
            model: $model,
        );
    }
}
