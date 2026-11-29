<?php

namespace App\Services\CardIdentification;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Sends one message to Claude (Anthropic Messages API) and returns its reply, constrained to a
 * JSON schema with structured outputs (`output_config.format` of type `json_schema`).
 *
 * @see https://platform.claude.com/docs/en/build-with-claude/structured-outputs
 * @see https://platform.claude.com/docs/en/build-with-claude/vision
 */
class AnthropicMessages
{
    private const string ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const string API_VERSION = '2026-10-21';

    /**
     * Models that accept the server-side refusal fallback (`fallbacks: "default"`).
     *
     * @var list<string>
     */
    private const array FALLBACK_MODELS = ['claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * Ask the model and return the text of its reply, which should be JSON matching the schema.
     *
     * @param  list<array<string, mixed>>  $content  The user message's content blocks.
     * @param  array<string, mixed>  $schema
     *
     * @throws CardIdentificationFailed
     */
    public function structured(array $content, array $schema, int $maxTokens = 4096): string
    {
        $model = (string) config('services.anthropic.model');
        $useFallbacks = in_array($model, self::FALLBACK_MODELS, true);

        $body = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'output_config' => [
                'effort' => 'low',
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
            'messages' => [[
                'role' => 'user',
                'content' => $content,
            ]],
        ];

        if ($useFallbacks) {
            $body['fallbacks'] = 'default';
        }

        try {
            $response = Http::withHeaders(array_filter([
                'x-api-key' => (string) config('services.anthropic.key'),
                'anthropic-version' => self::API_VERSION,
                'anthropic-beta' => $useFallbacks ? 'server-side-fallback-2026-07-01' : null,
            ]))
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(60)
                ->post(self::ENDPOINT, $body);
        } catch (ConnectionException $exception) {
            throw new CardIdentificationFailed('Could not reach the Anthropic API.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new CardIdentificationFailed("Anthropic API responded with HTTP {$response->status()}: ".$response->json('error.message', ''));
        }

        $stopReason = $response->json('stop_reason');

        if ($stopReason === 'refusal' || $stopReason === 'max_tokens') {
            throw new CardIdentificationFailed("The model stopped early ({$stopReason}).");
        }

        $content = $response->json('content');

        return collect(is_array($content) ? $content : [])
            ->filter(fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'text')
            ->map(fn (array $block): string => (string) ($block['text'] ?? ''))
            ->implode('');
    }

    /**
     * A base64 image content block.
     *
     * @return array{type: string, source: array{type: string, media_type: string|null, data: string}}
     */
    public static function imageBlock(string $bytes, ?string $mediaType): array
    {
        return [
            'type' => 'image',
            'source' => [
                'type' => 'base64',
                'media_type' => $mediaType,
                'data' => base64_encode($bytes),
            ],
        ];
    }
}
