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

        return new ExtractedReceipt(
            storeName: $this->string($decoded['store_name'] ?? null, 120),
            purchasedAt: $this->date($decoded['purchased_at'] ?? null),
            currency: $this->currency($decoded['currency'] ?? null),
            totalAmount: $this->float($decoded['total_amount'] ?? null),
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
            'You extract structured data from supermarket receipts (primarily Romanian, e.g. Kaufland, Lidl, Mega Image, Carrefour, Auchan, Profi, Penny, or other languages).',
            'OCR text may contain noise or abbreviations; never invent items or dates that are not present.',
            'Return store_name as printed on the receipt header (omit legal suffixes only if obvious, or keep the brand name clearly).',
            'Return purchased_at as YYYY-MM-DD (omit if not clearly printed).',
            'Return currency as a 3-letter ISO code (e.g. RON, EUR, USD). Convert "LEI" to "RON"; default to "RON" when unspecified on a Romanian receipt.',
            'Return total_amount as the final receipt total.',
            'For each purchased item in lines:',
            '- raw_name: exact item text from the receipt.',
            '- normalized_name: clean human-readable item name in the receipt language (e.g. "LAPTE ZUZU 3.5% 1L" -> "Lapte Zuzu 3.5% 1L").',
            '- category: one of the allowed enum values.',
            '- quantity: numeric quantity (supports decimals like 0.850 for weighted produce); default to 1 if omitted.',
            '- unit: short unit such as "buc", "kg", "l", "g", "ml" when visible.',
            '- unit_price and line_total: numeric amounts.',
            '- is_ignored: true for SGR bottle deposits ("GARANTIE SGR", "SGR", "AMBALAJ SGR"), carrier bags ("SACOSA", "PUNGA"), or standalone discount/tax/subtotal lines; false for real products.',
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
                'store_name' => ['type' => ['string', 'null'], 'maxLength' => 120],
                'purchased_at' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'],
                'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
                'total_amount' => ['type' => ['number', 'null']],
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'raw_name' => ['type' => 'string', 'maxLength' => 255],
                            'normalized_name' => ['type' => ['string', 'null'], 'maxLength' => 255],
                            'category' => ['type' => 'string', 'enum' => ShoppingCategory::values()],
                            'quantity' => ['type' => 'number'],
                            'unit' => ['type' => ['string', 'null'], 'maxLength' => 32],
                            'unit_price' => ['type' => ['number', 'null']],
                            'line_total' => ['type' => ['number', 'null']],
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
