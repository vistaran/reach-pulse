<?php

return [
    'default_provider' => env('AI_DEFAULT_PROVIDER', 'deepseek'),
    'research_provider' => env('AI_RESEARCH_PROVIDER', env('AI_DEFAULT_PROVIDER', 'deepseek')),
    'writing_provider' => env('AI_WRITING_PROVIDER', env('AI_DEFAULT_PROVIDER', 'deepseek')),
    'review_provider' => env('AI_REVIEW_PROVIDER', env('AI_DEFAULT_PROVIDER', 'deepseek')),
    'fallback_provider' => env('AI_FALLBACK_PROVIDER'),

    'deepseek' => [
        'api_key' => env('DEEPSEEK_API_KEY'),
        'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
        'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.0-flash'),
        'base_url' => rtrim((string) env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'), '/'),
    ],

    'firecrawl' => [
        'base_url' => rtrim((string) env('FIRECRAWL_BASE_URL', ''), '/'),
        'api_key' => env('FIRECRAWL_API_KEY'),
        'api_version' => env('FIRECRAWL_API_VERSION', 'v1'),
    ],

    'searxng' => [
        'base_url' => rtrim((string) env('SEARXNG_BASE_URL', ''), '/'),
    ],

    'limits' => [
        'max_search_queries' => (int) env('AI_MAX_SEARCH_QUERIES', 3),
        'max_pages' => (int) env('AI_MAX_PAGES', 6),
        'max_crawl_depth' => (int) env('AI_MAX_CRAWL_DEPTH', 2),
        'max_content_chars' => (int) env('AI_MAX_CONTENT_CHARS', 12000),
        'max_retries' => (int) env('AI_MAX_RETRIES', 2),
        'max_concurrent_jobs' => (int) env('AI_MAX_CONCURRENT_JOBS', 3),
        'max_tokens' => (int) env('AI_MAX_TOKENS', 120000),
        'cache_hours' => (int) env('AI_RESEARCH_CACHE_HOURS', 168),
        'cost_limit_usd' => (float) env('AI_COST_LIMIT_USD', 25),
        'requests_per_minute' => (int) env('AI_REQUESTS_PER_MINUTE', 30),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 45),
        'research_max_output_tokens' => (int) env('AI_RESEARCH_MAX_OUTPUT_TOKENS', 1400),
        'writing_max_output_tokens' => (int) env('AI_WRITING_MAX_OUTPUT_TOKENS', 1200),
        'review_max_output_tokens' => (int) env('AI_REVIEW_MAX_OUTPUT_TOKENS', 800),
        'template_max_output_tokens' => (int) env('AI_TEMPLATE_MAX_OUTPUT_TOKENS', 3500),
    ],

    'pricing' => [
        'deepseek' => [
            'input_per_million' => (float) env('DEEPSEEK_INPUT_COST_PER_MILLION', 0.14),
            'output_per_million' => (float) env('DEEPSEEK_OUTPUT_COST_PER_MILLION', 0.28),
        ],
        'gemini' => [
            'input_per_million' => (float) env('GEMINI_INPUT_COST_PER_MILLION', 0.10),
            'output_per_million' => (float) env('GEMINI_OUTPUT_COST_PER_MILLION', 0.40),
        ],
    ],

    'company' => [
        'name' => env('COMPANY_NAME', 'Vistaran Technologies'),
        'description' => env('AI_COMPANY_DESCRIPTION', ''),
        'products_and_services' => env('AI_PRODUCTS_AND_SERVICES', ''),
        'value_proposition' => env('AI_VALUE_PROPOSITION', ''),
    ],
];
