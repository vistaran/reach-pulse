<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiSetting extends Model
{
    protected $fillable = [
        'default_provider',
        'research_provider',
        'writing_provider',
        'review_provider',
        'fallback_provider',
        'deepseek_model',
        'gemini_model',
        'deepseek_api_key',
        'gemini_api_key',
        'firecrawl_base_url',
        'firecrawl_api_key',
        'searxng_base_url',
        'max_search_queries',
        'max_pages',
        'max_crawl_depth',
        'max_content_chars',
        'max_retries',
        'max_concurrent_jobs',
        'max_tokens',
        'cache_hours',
        'cost_limit_usd',
        'requests_per_minute',
        'company_name',
        'company_description',
        'products_and_services',
        'value_proposition',
    ];

    protected $hidden = [
        'deepseek_api_key',
        'gemini_api_key',
        'firecrawl_api_key',
    ];

    protected function casts(): array
    {
        return [
            'deepseek_api_key' => 'encrypted',
            'gemini_api_key' => 'encrypted',
            'firecrawl_api_key' => 'encrypted',
            'cost_limit_usd' => 'float',
        ];
    }
}
