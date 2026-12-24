<?php

namespace App\Services\Research;

use App\Exceptions\AiException;
use App\Services\Ai\AiConfig;
use App\Support\UrlSafety;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SearxngService
{
    public function __construct(private readonly AiConfig $config) {}

    public function isConfigured(): bool
    {
        return trim((string) $this->config->get('searxng_base_url')) !== '';
    }

    /**
     * @return array<int, array{url: string, title: string, snippet: string}>
     */
    public function search(string $query, int $limit = 5): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        $base = UrlSafety::normalizeServiceEndpoint((string) $this->config->get('searxng_base_url'));

        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->get($base . '/search', [
                    'q' => $query,
                    'format' => 'json',
                    'categories' => 'general',
                    'language' => 'en',
                ]);
        } catch (ConnectionException) {
            Log::warning('SearXNG is unavailable.', ['configured' => true]);

            return [];
        }

        if (!$response->successful()) {
            Log::warning('SearXNG search failed.', ['status' => $response->status()]);

            return [];
        }

        $results = $response->json('results');
        if (!is_array($results)) {
            return [];
        }

        $pages = [];
        foreach ($results as $result) {
            if (!is_array($result) || !is_string($result['url'] ?? null)) {
                continue;
            }
            try {
                $url = UrlSafety::normalize($result['url']);
            } catch (AiException) {
                continue;
            }
            $pages[] = [
                'url' => $url,
                'title' => (string) ($result['title'] ?? ''),
                'snippet' => mb_substr((string) ($result['content'] ?? ''), 0, 300),
            ];
            if (count($pages) >= $limit) {
                break;
            }
        }

        return $pages;
    }
}
