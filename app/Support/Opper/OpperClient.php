<?php

namespace App\Support\Opper;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thin HTTP client for the Opper gateway.
 *
 * Centralises base URL handling, bearer authentication, timeouts, and error
 * extraction for both `/ocr` (inline base64 document upload) and
 * `/compat/chat/completions` (JSON-schema structured extraction).
 */
final class OpperClient
{
    public function __construct(
        public readonly string $baseUrl = 'https://api.opper.ai',
        public readonly ?string $apiKey = null,
        public readonly string $model = '',
        public readonly int $timeout = 60,
    ) {}

    /**
     * Build a client from a standard module config array.
     *
     * @param  array{base_url?: string, api_key?: string|null, model?: string, timeout?: int}  $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            baseUrl: (string) ($config['base_url'] ?? 'https://api.opper.ai'),
            apiKey: isset($config['api_key']) ? (string) $config['api_key'] : null,
            model: (string) ($config['model'] ?? ''),
            timeout: (int) ($config['timeout'] ?? 60),
        );
    }

    /**
     * Run OCR on raw document bytes sent inline as base64.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function ocr(string $bytes, string $documentName, ?string $model = null, array $parameters = []): array
    {
        $payload = [
            'model' => $model ?? $this->model,
            'document' => [
                'type' => 'base64',
                'content' => base64_encode($bytes),
                'document_name' => $documentName,
            ],
        ];

        if ($parameters !== []) {
            $payload['parameters'] = $parameters;
        }

        $response = $this->request()->post($this->url('/ocr'), $payload);

        if ($response->failed()) {
            logger()->error('Opper OCR request failed: '.$response->status().' '.$response->body());
            throw new RuntimeException($this->errorMessage($response));
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Run a structured JSON-schema chat completion and return the decoded object.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $extraPayload
     * @return array<string, mixed>|null
     */
    public function chatJsonSchema(
        string $systemPrompt,
        string $userContent,
        string $schemaName,
        array $schema,
        ?string $model = null,
        array $extraPayload = [],
    ): ?array {
        $payload = [
            'model' => $model ?? $this->model,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $systemPrompt,
                ],
                [
                    'role' => 'user',
                    'content' => $userContent,
                ],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => $schemaName,
                    'schema' => $schema,
                ],
            ],
            ...$extraPayload,
        ];

        $response = $this->request()->post($this->url('/compat/chat/completions'), $payload);

        if ($response->failed()) {
            Log::warning('Opper chat completion failed.', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new RuntimeException($this->errorMessage($response));
        }

        $content = $response->json('choices.0.message.content');
        $finishReason = $response->json('choices.0.finish_reason');

        if (! is_string($content)) {
            Log::warning('Opper chat completion returned no string content.', [
                'schema' => $schemaName,
                'content_type' => get_debug_type($content),
            ]);

            return null;
        }

        if ($finishReason === 'length' || $content === '') {
            Log::warning('Opper chat completion truncated or empty.', [
                'schema' => $schemaName,
                'finish_reason' => $finishReason,
                'model' => $model ?? $this->model,
            ]);

            if ($content === '') {
                return null;
            }
        }

        $cleaned = trim($content);

        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $cleaned, $matches) === 1) {
            $cleaned = trim($matches[1]);
        }

        /** @var mixed $decoded */
        $decoded = json_decode($cleaned, true);

        if (! is_array($decoded)) {
            $start = strpos($cleaned, '{');
            $end = strrpos($cleaned, '}');

            if ($start !== false && $end !== false && $end > $start) {
                /** @var mixed $decoded */
                $decoded = json_decode(substr($cleaned, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($decoded)) {
            Log::warning('Opper chat completion returned invalid JSON.', [
                'schema' => $schemaName,
                'content' => mb_substr($content, 0, 500),
            ]);

            return null;
        }

        return $decoded;
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) $this->apiKey)
            ->timeout($this->timeout)
            ->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }

    private function errorMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return trim(is_string($message) && $message !== '' ? $message : 'HTTP '.$response->status());
    }
}
