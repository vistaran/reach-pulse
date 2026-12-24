<?php

namespace App\Services\Ai;

use App\Exceptions\AiException;

class DeepSeekProvider implements AIProviderInterface
{
    use SendsAiHttpRequests;

    public function __construct(private readonly AiConfig $config) {}

    public function name(): string
    {
        return 'deepseek';
    }

    public function isConfigured(): bool
    {
        return $this->config->providerConfigured('deepseek');
    }

    public function completeJson(string $system, string $user, ?string $model, float $temperature, int $maxTokens): array
    {
        $model = $model ?: $this->config->modelFor('deepseek');
        $base = rtrim((string) $this->config->get('deepseek_base_url'), '/');
        $payload = [
            'model' => $model,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ];

        $json = $this->postJson(
            $base . '/chat/completions',
            $payload,
            ['Authorization' => 'Bearer ' . $this->config->get('deepseek_api_key')],
            (int) $this->config->get('timeout_seconds', 45),
            (int) $this->config->get('max_retries', 2)
        );

        $content = $json['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new AiException('DeepSeek returned an empty response.', 'invalid_response', true);
        }

        return [
            'content' => $content,
            'model' => (string) ($json['model'] ?? $model),
            'input_tokens' => (int) ($json['usage']['prompt_tokens'] ?? 0),
            'output_tokens' => (int) ($json['usage']['completion_tokens'] ?? 0),
        ];
    }
}
