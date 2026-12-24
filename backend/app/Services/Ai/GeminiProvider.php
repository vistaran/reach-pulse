<?php

namespace App\Services\Ai;

use App\Exceptions\AiException;

class GeminiProvider implements AIProviderInterface
{
    use SendsAiHttpRequests;

    public function __construct(private readonly AiConfig $config) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function isConfigured(): bool
    {
        return $this->config->providerConfigured('gemini');
    }

    public function completeJson(string $system, string $user, ?string $model, float $temperature, int $maxTokens): array
    {
        $model = $model ?: $this->config->modelFor('gemini');
        $base = rtrim((string) $this->config->get('gemini_base_url'), '/');
        $url = $base . '/models/' . rawurlencode($model) . ':generateContent';
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $user]]],
            ],
            'generationConfig' => [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens,
                'responseMimeType' => 'application/json',
            ],
        ];

        $json = $this->postJson(
            $url,
            $payload,
            ['x-goog-api-key' => (string) $this->config->get('gemini_api_key')],
            (int) $this->config->get('timeout_seconds', 45),
            (int) $this->config->get('max_retries', 2)
        );

        $content = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new AiException('Gemini returned an empty response.', 'invalid_response', true);
        }

        return [
            'content' => $content,
            'model' => (string) ($json['modelVersion'] ?? $model),
            'input_tokens' => (int) ($json['usageMetadata']['promptTokenCount'] ?? 0),
            'output_tokens' => (int) ($json['usageMetadata']['candidatesTokenCount'] ?? 0),
        ];
    }
}
