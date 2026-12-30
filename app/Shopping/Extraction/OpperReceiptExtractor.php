<?php

namespace App\Shopping\Extraction;

use App\Shopping\Enums\ShoppingCategory;
use App\Support\Opper\OpperClient;
use RuntimeException;

/**
 * Extracts structured receipt data using Opper's JSON-schema chat completions.
 *
 * Uses a Romanian-first (multi-lingual ready) prompt so supermarket receipts
 * with abbreviated labels, SGR deposit lines, and weighted produce parse
 * cleanly into canonical line items.
 */
class OpperReceiptExtractor implements ReceiptExtractor
{
    /**
     * @param  array{base_url?: string, api_key?: string|null, model?: string, timeout?: int}  $config
     */
    public function __construct(private readonly array $config) {}

    /**
     * Parse OCR markdown into a structured receipt, or return null on failure.
     */
    public function extract(string $markdown): ?ExtractedReceipt
    {
        $markdown = trim($markdown);

        if ($markdown === '') {
            return null;
        }

        try {
            $decoded = OpperClient::fromConfig($this->config)->chatJsonSchema(
                systemPrompt: $this->instructions(),
                userContent: mb_substr($markdown, 0, 24_000),
                schemaName: 'shopping_receipt',
                schema: $this->schema(),
                extraPayload: ['max_tokens' => 16_384],
            );
        } catch (RuntimeException) {
            return null;
        }

        if ($decoded === null) {
            return null;
        }

        return $this->map($decoded);
    }

    /**
     * Map decoded JSON into a strongly typed ExtractedReceipt.
     *
     * @param  array<string, mixed>  $decoded
     */
    private function map(array $decoded): ExtractedReceipt
    {
        $lines = [];

        if (is_array($decoded['lines'] ?? null)) {
            foreach ($decoded['lines'] as $rawLine) {
                if (! is_array($rawLine)) {
                    continue;
                }

                $mapped = $this->mapLine($rawLine);

                if ($mapped !== null) {
                    $lines[] = $mapped;
                }
            }
        }

        $total = $this->float($decoded['total_amount'] ?? null);

        return new ExtractedReceipt(
            storeName: $this->string($decoded['store_name'] ?? null, 120),
            purchasedAt: $this->date($decoded['purchased_at'] ?? null),
            currency: $this->currency($decoded['currency'] ?? null),
            totalAmount: $total !== null && $total > 0 ? $total : null,
            lines: $lines,
            model: isset($this->config['model']) && $this->config['model'] !== ''
                ? $this->config['model']
                : null,
        );
    }

    /**
     * Map one decoded line item, returning null if it has no raw name.
     *
     * @param  array<string, mixed>  $line
     */
    private function mapLine(array $line): ?ExtractedReceiptLine
    {
        $rawName = $this->string($line['raw_name'] ?? null, 255);

        if ($rawName === null) {
            return null;
        }

        $quantity = $this->float($line['quantity'] ?? null);
        $categoryValue = is_string($line['category'] ?? null) ? $line['category'] : '';
        $category = ShoppingCategory::tryFrom($categoryValue) ?? ShoppingCategory::Other;

        return new ExtractedReceiptLine(
            rawName: $rawName,
            normalizedName: $this->string($line['normalized_name'] ?? null, 255),
            category: $category,
            quantity: $quantity !== null && $quantity > 0 ? round($quantity, 3) : 1.0,
            unit: $this->string($line['unit'] ?? null, 32),
            unitPrice: $this->float($line['unit_price'] ?? null),
            lineTotal: $this->float($line['line_total'] ?? null),
            isIgnored: (bool) ($line['is_ignored'] ?? false),
        );
    }

    private function string(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function currency(mixed $value): string
    {
        $default = strtoupper((string) config('shopping.default_currency', 'RON'));

        if (! is_string($value)) {
            return $default;
        }

        $clean = strtoupper(trim($value));

        if ($clean === 'LEI') {
            return 'RON';
        }

        return preg_match('/^[A-Z]{3}$/', $clean) === 1 ? $clean : $default;
    }

    private function float(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 3);
        }

        if (is_string($value) && is_numeric(str_replace(',', '.', trim($value)))) {
            return round((float) str_replace(',', '.', trim($value)), 3);
        }

        return null;
    }

    /**
     * Romanian-first, multi-lingual ready extraction instructions.
     */
    private function instructions(): string
    {
        return implode("\n", [
            'Extract structured data from supermarket receipts (primarily Romanian: Kaufland, Lidl, Mega Image, Carrefour, Auchan, Profi, Penny, or other languages).',
            'Output concise JSON directly without overthinking. Never invent items or dates not present in the OCR text.',
            'Every schema field may be required in strict mode. For any unknown string field (store_name, purchased_at, unit), return an empty string "" — never invent values and never debate omitting fields. For any unknown numeric field (total_amount, unit_price, line_total), return 0.',
            'Deduplicate repeated OCR blocks if the same items appear twice in the scan.',
            'store_name: brand name from the header; fix obvious OCR typos in brand names (e.g. "KAOFLAND" -> "Kaufland") and strip legal suffixes, or "" if unknown.',
            'purchased_at: YYYY-MM-DD, or "" if not clearly printed.',
            'currency: 3-letter ISO code (convert "LEI" to "RON"; default "RON" for Romanian receipts).',
            'total_amount: final receipt total, or 0 if unknown.',
            'lines:',
            '- raw_name: exact item text from the receipt.',
            '- normalized_name: clean item name in the receipt language (e.g. "LAPTE ZUZU 3.5% 1L" -> "Lapte Zuzu 3.5% 1L").',
            '- category: one of the allowed enum values.',
            '- quantity: numeric (supports decimals like 0.850 for weighted produce); default 1 if unclear.',
            '- unit: short unit ("buc", "kg", "l", "g", "ml") when visible, or "" if unknown.',
            '- unit_price and line_total: numeric amounts, or 0 if unknown.',
            '- is_ignored: true for SGR deposits ("GARANTIE SGR", "SGR", "AMBALAJ SGR"), carrier bags ("SACOSA", "PUNGA"), or standalone discount/tax/subtotal lines; false for real products.',
            '',
            'Example input:',
            "KAOFLAND ROMANIA\nLAPTE ZUZU 3.5% 1L 7.49\nROSII CIORCHINE KG 0.650 x 9.99 6.49\nGARANTIE AMBALAJ 0.50\nTOTAL LEI 14.48",
            'Example JSON:',
            '{"store_name":"Kaufland","purchased_at":"","currency":"RON","total_amount":14.48,"lines":[{"raw_name":"LAPTE ZUZU 3.5% 1L","normalized_name":"Lapte Zuzu 3.5% 1L","category":"dairy","quantity":1,"unit":"l","unit_price":7.49,"line_total":7.49,"is_ignored":false},{"raw_name":"ROSII CIORCHINE KG","normalized_name":"Roșii ciorchine","category":"produce","quantity":0.65,"unit":"kg","unit_price":9.99,"line_total":6.49,"is_ignored":false},{"raw_name":"GARANTIE AMBALAJ","normalized_name":"Garanție ambalaj","category":"other","quantity":1,"unit":"buc","unit_price":0.5,"line_total":0.5,"is_ignored":true}]}',
        ]);
    }

    /**
     * JSON schema constraining the extractor response.
     *
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'store_name' => ['type' => 'string', 'maxLength' => 120],
                'purchased_at' => ['type' => 'string', 'description' => 'YYYY-MM-DD, or empty string "" if not printed'],
                'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
                'total_amount' => ['type' => 'number'],
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'raw_name' => ['type' => 'string', 'maxLength' => 255],
                            'normalized_name' => ['type' => 'string', 'maxLength' => 255],
                            'category' => ['type' => 'string', 'enum' => ShoppingCategory::values()],
                            'quantity' => ['type' => 'number'],
                            'unit' => ['type' => 'string', 'maxLength' => 32],
                            'unit_price' => ['type' => 'number'],
                            'line_total' => ['type' => 'number'],
                            'is_ignored' => ['type' => 'boolean'],
                        ],
                        'required' => ['raw_name', 'category', 'quantity', 'is_ignored'],
                    ],
                ],
            ],
            'required' => ['currency', 'lines'],
        ];
    }
}
