<?php

namespace App\Services\Ai;

interface AIProviderInterface
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * @return array{content: string, model: string, input_tokens: int, output_tokens: int}
     */
    public function completeJson(string $system, string $user, ?string $model, float $temperature, int $maxTokens): array;
}
