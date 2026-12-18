<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Models\AuditLog;
use App\Services\Ai\AiConfig;
use App\Services\Research\FirecrawlService;
use App\Support\UrlSafety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiSettingsController extends Controller
{
    public function options(AiConfig $config): JsonResponse
    {
        $public = $config->publicSettings();

        return response()->json([
            'providers' => $public['providers'],
            'default_provider' => $public['default_provider'],
            'research_provider' => $public['research_provider'],
            'writing_provider' => $public['writing_provider'],
            'review_provider' => $public['review_provider'],
            'firecrawl_configured' => $public['firecrawl_configured'],
            'searxng_configured' => $public['searxng_configured'],
            'human_approval_required' => true,
        ]);
    }

    public function show(AiConfig $config): JsonResponse
    {
        return response()->json(['data' => $config->publicSettings()]);
    }

    public function update(Request $request, AiConfig $config): JsonResponse
    {
        $validated = $request->validate([
            'default_provider' => ['required', 'in:deepseek,gemini'],
            'research_provider' => ['required', 'in:deepseek,gemini'],
            'writing_provider' => ['required', 'in:deepseek,gemini'],
            'review_provider' => ['required', 'in:deepseek,gemini'],
            'fallback_provider' => ['nullable', 'in:deepseek,gemini'],
            'deepseek_model' => ['nullable', 'string', 'max:100'],
            'gemini_model' => ['nullable', 'string', 'max:100'],
            'deepseek_api_key' => ['nullable', 'string', 'max:500'],
            'gemini_api_key' => ['nullable', 'string', 'max:500'],
            'clear_deepseek_api_key' => ['boolean'],
            'clear_gemini_api_key' => ['boolean'],
            'clear_firecrawl_api_key' => ['boolean'],
            'firecrawl_base_url' => ['nullable', 'string', 'max:255'],
            'firecrawl_api_key' => ['nullable', 'string', 'max:500'],
            'searxng_base_url' => ['nullable', 'string', 'max:255'],
            'max_search_queries' => ['integer', 'min:0', 'max:10'],
            'max_pages' => ['integer', 'min:1', 'max:20'],
            'max_crawl_depth' => ['integer', 'min:1', 'max:3'],
            'max_content_chars' => ['integer', 'min:1000', 'max:50000'],
            'max_retries' => ['integer', 'min:1', 'max:5'],
            'max_concurrent_jobs' => ['integer', 'min:1', 'max:20'],
            'max_tokens' => ['integer', 'min:1000', 'max:2000000'],
            'cache_hours' => ['integer', 'min:1', 'max:8760'],
            'cost_limit_usd' => ['numeric', 'min:0', 'max:10000'],
            'requests_per_minute' => ['integer', 'min:1', 'max:600'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'company_description' => ['nullable', 'string', 'max:5000'],
            'products_and_services' => ['nullable', 'string', 'max:5000'],
            'value_proposition' => ['nullable', 'string', 'max:5000'],
        ]);

        foreach (['firecrawl_base_url', 'searxng_base_url'] as $field) {
            if (!empty($validated[$field])) {
                $validated[$field] = UrlSafety::normalizeServiceEndpoint($validated[$field]);
            }
        }

        $secrets = ['deepseek_api_key', 'gemini_api_key', 'firecrawl_api_key'];
        $payload = collect($validated)->except([
            ...$secrets,
            'clear_deepseek_api_key',
            'clear_gemini_api_key',
            'clear_firecrawl_api_key',
        ])->all();

        $row = AiSetting::query()->first() ?? new AiSetting();
        $row->fill($payload);

        foreach ($secrets as $secret) {
            $clear = (bool) ($validated['clear_' . $secret] ?? false);
            if ($clear) {
                $row->{$secret} = null;
                continue;
            }
            if (!empty($validated[$secret])) {
                $row->{$secret} = $validated[$secret];
            }
        }

        $row->save();

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'ai_settings_updated',
            'entity_type' => 'ai_settings',
            'entity_id' => $row->id,
            'new_values' => ['providers' => [
                $row->research_provider,
                $row->writing_provider,
                $row->review_provider,
            ]],
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['data' => $config->publicSettings()]);
    }

    public function testFirecrawl(Request $request, FirecrawlService $firecrawl, AiConfig $config): JsonResponse
    {
        $validated = $request->validate([
            'firecrawl_base_url' => ['nullable', 'string', 'max:255'],
            'firecrawl_api_key' => ['nullable', 'string', 'max:500'],
        ]);

        $base = $validated['firecrawl_base_url'] ?? (string) $config->get('firecrawl_base_url');
        $key = $validated['firecrawl_api_key'] ?? null;
        if ($key === null || $key === '') {
            $key = $config->get('firecrawl_api_key');
        }

        if (trim((string) $base) === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Set the Firecrawl base URL before testing the connection.',
            ], 422);
        }

        $result = $firecrawl->probe($base, is_string($key) ? $key : null);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
