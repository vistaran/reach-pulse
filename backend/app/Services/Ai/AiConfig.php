<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Schema;

class AiConfig
{
    public function get(string $key, mixed $default = null): mixed
    {
        $values = $this->all();

        return $values[$key] ?? $default;
    }

    /**
     * Runtime settings, including secrets. Do not return this from HTTP responses.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $limits = config('ai.limits', []);
        $row = $this->row();

        return [
            'default_provider' => $row?->default_provider ?: config('ai.default_provider', 'deepseek'),
            'research_provider' => $row?->research_provider ?: config('ai.research_provider', 'deepseek'),
            'writing_provider' => $row?->writing_provider ?: config('ai.writing_provider', 'deepseek'),
            'review_provider' => $row?->review_provider ?: config('ai.review_provider', 'deepseek'),
            'fallback_provider' => $row?->fallback_provider ?: config('ai.fallback_provider'),
            'deepseek_model' => $row?->deepseek_model ?: config('ai.deepseek.model'),
            'gemini_model' => $row?->gemini_model ?: config('ai.gemini.model'),
            'deepseek_api_key' => $this->secret($row, 'deepseek_api_key', config('ai.deepseek.api_key')),
            'gemini_api_key' => $this->secret($row, 'gemini_api_key', config('ai.gemini.api_key')),
            'deepseek_base_url' => config('ai.deepseek.base_url'),
            'gemini_base_url' => config('ai.gemini.base_url'),
            'firecrawl_base_url' => $row?->firecrawl_base_url ?: config('ai.firecrawl.base_url'),
            'firecrawl_api_key' => $this->secret($row, 'firecrawl_api_key', config('ai.firecrawl.api_key')),
            'firecrawl_api_version' => config('ai.firecrawl.api_version', 'v1'),
            'searxng_base_url' => $row?->searxng_base_url ?: config('ai.searxng.base_url'),
            'max_search_queries' => (int) ($row?->max_search_queries ?? $limits['max_search_queries'] ?? 3),
            'max_pages' => (int) ($row?->max_pages ?? $limits['max_pages'] ?? 6),
            'max_crawl_depth' => (int) ($row?->max_crawl_depth ?? $limits['max_crawl_depth'] ?? 2),
            'max_content_chars' => (int) ($row?->max_content_chars ?? $limits['max_content_chars'] ?? 12000),
            'max_retries' => (int) ($row?->max_retries ?? $limits['max_retries'] ?? 2),
            'max_concurrent_jobs' => (int) ($row?->max_concurrent_jobs ?? $limits['max_concurrent_jobs'] ?? 3),
            'max_tokens' => (int) ($row?->max_tokens ?? $limits['max_tokens'] ?? 120000),
            'cache_hours' => (int) ($row?->cache_hours ?? $limits['cache_hours'] ?? 168),
            'cost_limit_usd' => (float) ($row?->cost_limit_usd ?? $limits['cost_limit_usd'] ?? 25),
            'requests_per_minute' => (int) ($row?->requests_per_minute ?? $limits['requests_per_minute'] ?? 30),
            'timeout_seconds' => (int) ($limits['timeout_seconds'] ?? 45),
            'research_max_output_tokens' => (int) ($limits['research_max_output_tokens'] ?? 1400),
            'writing_max_output_tokens' => (int) ($limits['writing_max_output_tokens'] ?? 1200),
            'review_max_output_tokens' => (int) ($limits['review_max_output_tokens'] ?? 800),
            'company_name' => $row?->company_name ?: config('ai.company.name'),
            'company_description' => $row?->company_description ?: config('ai.company.description'),
            'products_and_services' => $row?->products_and_services ?: config('ai.company.products_and_services'),
            'value_proposition' => $row?->value_proposition ?: config('ai.company.value_proposition'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function publicSettings(): array
    {
        $all = $this->all();
        unset($all['deepseek_api_key'], $all['gemini_api_key'], $all['firecrawl_api_key'], $all['deepseek_base_url'], $all['gemini_base_url']);

        $all['deepseek_configured'] = $this->providerConfigured('deepseek');
        $all['gemini_configured'] = $this->providerConfigured('gemini');
        $all['firecrawl_configured'] = trim((string) $this->get('firecrawl_base_url')) !== '';
        $all['searxng_configured'] = trim((string) $this->get('searxng_base_url')) !== '';
        $all['providers'] = $this->configuredProviders();

        return $all;
    }

    public function providerConfigured(string $provider): bool
    {
        $key = $provider === 'gemini' ? 'gemini_api_key' : 'deepseek_api_key';

        return trim((string) $this->get($key)) !== '';
    }

    /**
     * @return array<int, array{name: string, model: string}>
     */
    public function configuredProviders(): array
    {
        $providers = [];
        if ($this->providerConfigured('deepseek')) {
            $providers[] = ['name' => 'deepseek', 'model' => (string) $this->get('deepseek_model')];
        }
        if ($this->providerConfigured('gemini')) {
            $providers[] = ['name' => 'gemini', 'model' => (string) $this->get('gemini_model')];
        }

        return $providers;
    }

    public function modelFor(string $provider): string
    {
        return (string) ($provider === 'gemini' ? $this->get('gemini_model') : $this->get('deepseek_model'));
    }

    private function row(): ?AiSetting
    {
        if (!Schema::hasTable('ai_settings')) {
            return null;
        }

        return AiSetting::query()->first();
    }

    private function secret(?AiSetting $row, string $attribute, mixed $fallback): ?string
    {
        if ($row) {
            try {
                $value = $row->{$attribute};
                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            } catch (DecryptException) {
                // Fall back to the environment value when stored ciphertext cannot be read.
            }
        }

        $fallback = is_string($fallback) ? trim($fallback) : '';

        return $fallback !== '' ? $fallback : null;
    }
}
