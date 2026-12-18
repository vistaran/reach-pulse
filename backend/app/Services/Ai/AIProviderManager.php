<?php

namespace App\Services\Ai;

use App\Exceptions\AiException;
use App\Models\AiGenerationLog;
use App\Support\JsonResponseParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class AIProviderManager
{
    public function __construct(
        private readonly AiConfig $config,
        private readonly DeepSeekProvider $deepseek,
        private readonly GeminiProvider $gemini
    ) {}

    /**
     * @return array{data: array<string, mixed>, provider: string, model: string, prompt_version: string}
     */
    public function complete(
        string $role,
        string $system,
        string $user,
        string $promptVersion,
        ?int $generationJobId = null,
        ?int $campaignId = null,
        ?int $contactId = null,
        ?string $providerOverride = null,
        ?string $modelOverride = null
    ): array {
        $provider = $this->resolve($role, $providerOverride);
        $this->assertWithinRateLimit($provider->name());
        $this->assertBudget($generationJobId);

        [$temperature, $maxTokens] = $this->sampling($role);
        $user = str_replace(['<<<UNTRUSTED_PAGE>>>', '<<<END_UNTRUSTED_PAGE>>>'], '', $user);

        try {
            $result = $provider->completeJson($system, $user, $modelOverride, $temperature, $maxTokens);
            $used = $provider;
        } catch (AiException $exception) {
            $fallback = $this->fallbackFor($provider->name());
            if (!$fallback || !$this->shouldFallback($exception)) {
                $this->recordFailure($provider, $role, $promptVersion, $generationJobId, $campaignId, $contactId, $exception);
                throw $exception;
            }

            try {
                $result = $fallback->completeJson($system, $user, null, $temperature, $maxTokens);
                $used = $fallback;
            } catch (Throwable $fallbackError) {
                $this->recordFailure($provider, $role, $promptVersion, $generationJobId, $campaignId, $contactId, $exception);
                throw $exception;
            }
        }

        try {
            $data = JsonResponseParser::parse($result['content']);
        } catch (AiException $exception) {
            $this->recordFailure($used, $role, $promptVersion, $generationJobId, $campaignId, $contactId, $exception, $result);
            throw $exception;
        }

        $this->recordSuccess($used, $role, $promptVersion, $generationJobId, $campaignId, $contactId, $result);

        return [
            'data' => $data,
            'provider' => $used->name(),
            'model' => $result['model'],
            'prompt_version' => $promptVersion,
        ];
    }

    private function resolve(string $role, ?string $override): AIProviderInterface
    {
        $preferred = $override ?: (string) $this->config->get($role . '_provider', $this->config->get('default_provider', 'deepseek'));
        $provider = $this->make($preferred);
        if ($provider->isConfigured()) {
            return $provider;
        }

        $fallback = $this->fallbackFor($provider->name());
        if ($fallback) {
            return $fallback;
        }

        throw new AiException(ucfirst($provider->name()) . ' is not configured. Add an API key in AI settings.', 'not_configured');
    }

    private function make(string $name): AIProviderInterface
    {
        return $name === 'gemini' ? $this->gemini : $this->deepseek;
    }

    private function fallbackFor(string $current): ?AIProviderInterface
    {
        $name = (string) $this->config->get('fallback_provider');
        if ($name === '' || $name === $current) {
            return null;
        }

        $provider = $this->make($name);

        return $provider->isConfigured() ? $provider : null;
    }

    private function shouldFallback(AiException $exception): bool
    {
        return in_array($exception->kind, ['connection', 'provider', 'rate_limit', 'invalid_response'], true);
    }

    /**
     * @return array{0: float, 1: int}
     */
    private function sampling(string $role): array
    {
        return match ($role) {
            'writing' => [0.6, (int) $this->config->get('writing_max_output_tokens', 1200)],
            'review' => [0.1, (int) $this->config->get('review_max_output_tokens', 800)],
            default => [0.2, (int) $this->config->get('research_max_output_tokens', 1400)],
        };
    }

    private function assertWithinRateLimit(string $provider): void
    {
        $max = (int) $this->config->get('requests_per_minute', 30);
        if ($max < 1) {
            return;
        }

        $key = 'ai-rpm:' . $provider . ':' . now()->format('YmdHi');
        Cache::add($key, 0, now()->addMinutes(2));
        $count = (int) Cache::increment($key);
        if ($count > $max) {
            throw new AiException('Local AI rate limit reached. The job will retry shortly.', 'rate_limit', true, 20);
        }
    }

    private function assertBudget(?int $generationJobId): void
    {
        if (!$generationJobId) {
            return;
        }

        $spent = (float) AiGenerationLog::query()->where('generation_job_id', $generationJobId)->sum('cost');
        $limit = (float) $this->config->get('cost_limit_usd', 25);
        if ($limit > 0 && $spent >= $limit) {
            throw new AiException('The generation cost limit for this job has been reached.', 'budget');
        }

        $tokens = (int) AiGenerationLog::query()
            ->where('generation_job_id', $generationJobId)
            ->sum(DB::raw('input_tokens + output_tokens'));
        $maxTokens = (int) $this->config->get('max_tokens', 120000);
        if ($maxTokens > 0 && $tokens >= $maxTokens) {
            throw new AiException('The token limit for this generation job has been reached.', 'budget');
        }
    }

    /**
     * @param  array{content: string, model: string, input_tokens: int, output_tokens: int}|null  $result
     */
    private function recordFailure(
        AIProviderInterface $provider,
        string $role,
        string $promptVersion,
        ?int $generationJobId,
        ?int $campaignId,
        ?int $contactId,
        AiException $exception,
        ?array $result = null
    ): void {
        AiGenerationLog::create([
            'generation_job_id' => $generationJobId,
            'campaign_id' => $campaignId,
            'contact_id' => $contactId,
            'provider' => $provider->name(),
            'model' => $result['model'] ?? $this->config->modelFor($provider->name()),
            'operation' => $role,
            'prompt_version' => $promptVersion,
            'input_tokens' => $result['input_tokens'] ?? 0,
            'output_tokens' => $result['output_tokens'] ?? 0,
            'cost' => $this->cost($provider->name(), $result['input_tokens'] ?? 0, $result['output_tokens'] ?? 0),
            'status' => 'failed',
            'error_message' => mb_substr($exception->getMessage(), 0, 500),
            'metadata' => ['kind' => $exception->kind],
        ]);
    }

    /**
     * @param  array{content: string, model: string, input_tokens: int, output_tokens: int}  $result
     */
    private function recordSuccess(
        AIProviderInterface $provider,
        string $role,
        string $promptVersion,
        ?int $generationJobId,
        ?int $campaignId,
        ?int $contactId,
        array $result
    ): void {
        AiGenerationLog::create([
            'generation_job_id' => $generationJobId,
            'campaign_id' => $campaignId,
            'contact_id' => $contactId,
            'provider' => $provider->name(),
            'model' => $result['model'],
            'operation' => $role,
            'prompt_version' => $promptVersion,
            'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'],
            'cost' => $this->cost($provider->name(), $result['input_tokens'], $result['output_tokens']),
            'status' => 'success',
            'metadata' => ['prompt_version' => $promptVersion],
        ]);
    }

    private function cost(string $provider, int $inputTokens, int $outputTokens): float
    {
        $pricing = config('ai.pricing.' . $provider, []);
        $input = (float) ($pricing['input_per_million'] ?? 0);
        $output = (float) ($pricing['output_per_million'] ?? 0);

        return round(($inputTokens / 1000000) * $input + ($outputTokens / 1000000) * $output, 6);
    }
}
