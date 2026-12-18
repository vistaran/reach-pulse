<?php

namespace App\Services\Research;

use App\Exceptions\AiException;
use App\Services\Ai\AiConfig;
use App\Support\UrlSafety;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class FirecrawlService
{
    public function __construct(private readonly AiConfig $config) {}

    public function isConfigured(): bool
    {
        return trim((string) $this->config->get('firecrawl_base_url')) !== '';
    }

    /**
     * @return array{ok: bool, message: string, api_version: string|null, status_code: int|null}
     */
    public function probe(?string $baseUrl = null, ?string $apiKey = null): array
    {
        $base = $this->base($baseUrl);
        $version = (string) $this->config->get('firecrawl_api_version', 'v1');
        $headers = $this->headers($apiKey);

        try {
            $health = Http::timeout(15)->withHeaders($headers)->get($base . '/');
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'message' => 'Could not connect to the Firecrawl server. Check the base URL and that the existing deployment is running.',
                'api_version' => null,
                'status_code' => null,
            ];
        }

        try {
            $scrape = Http::timeout(20)->withHeaders($headers)->post($base . '/' . $version . '/scrape', [
                'url' => 'https://example.com',
                'formats' => ['markdown'],
                'onlyMainContent' => true,
            ]);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'message' => 'The Firecrawl host responded, but the scrape endpoint could not be reached.',
                'api_version' => $version,
                'status_code' => $health->status(),
            ];
        }

        if (in_array($scrape->status(), [401, 403], true)) {
            return [
                'ok' => false,
                'message' => 'Firecrawl rejected the API key. Authentication is enabled on this deployment.',
                'api_version' => $version,
                'status_code' => $scrape->status(),
            ];
        }

        if ($scrape->status() === 404 && $version !== 'v0') {
            return [
                'ok' => false,
                'message' => 'The ' . $version . ' scrape endpoint was not found. Set FIRECRAWL_API_VERSION to the version deployed on this server.',
                'api_version' => $version,
                'status_code' => 404,
            ];
        }

        if (!$scrape->successful()) {
            return [
                'ok' => false,
                'message' => 'Firecrawl responded with HTTP ' . $scrape->status() . '.',
                'api_version' => $version,
                'status_code' => $scrape->status(),
            ];
        }

        return [
            'ok' => true,
            'message' => 'Connected to the existing Firecrawl deployment and the scrape endpoint accepted the request.',
            'api_version' => $version,
            'status_code' => $scrape->status(),
        ];
    }

    /**
     * @return array{url: string, title: string, headings: array<int, string>, markdown: string, metadata: array<string, mixed>}
     */
    public function scrape(string $url): array
    {
        $safe = UrlSafety::normalize($url);
        $response = $this->request('post', '/scrape', [
            'url' => $safe,
            'formats' => ['markdown'],
            'onlyMainContent' => true,
        ]);

        $data = $response['data'] ?? $response;
        if (!is_array($data)) {
            throw new AiException('Firecrawl returned an unexpected scrape response.', 'provider', true);
        }

        return $this->normalizePage($data, $safe);
    }

    /**
     * @return array<int, array{url: string, title: string, headings: array<int, string>, markdown: string, metadata: array<string, mixed>}>
     */
    public function crawl(string $url, int $limit, int $depth): array
    {
        $safe = UrlSafety::normalize($url);
        $limit = max(1, $limit);
        $depth = max(1, $depth);
        $response = $this->request('post', '/crawl', [
            'url' => $safe,
            'limit' => $limit,
            'maxDepth' => $depth,
            'scrapeOptions' => [
                'formats' => ['markdown'],
                'onlyMainContent' => true,
            ],
        ]);

        if (!empty($response['id']) && !isset($response['data'])) {
            $response = $this->pollCrawl((string) $response['id']);
        }

        $rows = $response['data'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        $pages = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $page = $this->normalizePage($row, $safe);
            if ($page['markdown'] !== '') {
                $pages[] = $page;
            }
            if (count($pages) >= $limit) {
                break;
            }
        }

        return $pages;
    }

    /**
     * @return array<int, string>
     */
    public function discover(string $url, int $limit): array
    {
        $safe = UrlSafety::normalize($url);
        try {
            $response = $this->request('post', '/map', [
                'url' => $safe,
                'limit' => max(1, $limit),
            ]);
        } catch (AiException $exception) {
            if ($exception->kind === 'not_found') {
                return [];
            }
            throw $exception;
        }

        $links = $response['links'] ?? $response['data'] ?? [];
        if (!is_array($links)) {
            return [];
        }

        $urls = [];
        foreach ($links as $link) {
            $candidate = is_string($link) ? $link : (is_array($link) ? ($link['url'] ?? null) : null);
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }
            try {
                $urls[] = UrlSafety::normalize($candidate);
            } catch (AiException) {
                continue;
            }
            if (count($urls) >= $limit) {
                break;
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload): array
    {
        if (!$this->isConfigured()) {
            throw new AiException('Firecrawl is not configured. Set the base URL in AI settings.', 'not_configured');
        }

        $version = trim((string) $this->config->get('firecrawl_api_version', 'v1'), '/');
        $url = $this->base() . '/' . $version . $path;
        $attempt = 0;
        $tries = max(1, (int) $this->config->get('max_retries', 2));

        while ($attempt < $tries) {
            $attempt++;
            try {
                $response = Http::timeout((int) $this->config->get('timeout_seconds', 45))
                    ->withHeaders($this->headers())
                    ->acceptJson()
                    ->asJson()
                    ->send(strtoupper($method), $url, ['json' => $payload]);
            } catch (ConnectionException) {
                if ($attempt >= $tries) {
                    throw new AiException('Firecrawl is unavailable.', 'connection', true);
                }
                usleep(150000 * $attempt);
                continue;
            }

            if (in_array($response->status(), [401, 403], true)) {
                throw new AiException('Firecrawl authentication failed.', 'auth');
            }
            if ($response->status() === 404) {
                throw new AiException('Firecrawl endpoint was not found at ' . $path . '.', 'not_found');
            }
            if ($response->status() === 429) {
                if ($attempt >= $tries) {
                    throw new AiException('Firecrawl rate limit reached.', 'rate_limit', true, 30);
                }
                usleep(200000 * $attempt);
                continue;
            }
            if ($response->serverError()) {
                if ($attempt >= $tries) {
                    throw new AiException('Firecrawl returned an error.', 'provider', true);
                }
                usleep(150000 * $attempt);
                continue;
            }
            if (!$response->successful()) {
                throw new AiException('Firecrawl rejected the request.', 'provider');
            }

            $json = $response->json();
            if (!is_array($json)) {
                throw new AiException('Firecrawl returned an invalid response.', 'invalid_response', true);
            }

            return $json;
        }

        throw new AiException('Firecrawl request failed.', 'provider', true);
    }

    /**
     * @return array<string, mixed>
     */
    private function pollCrawl(string $id): array
    {
        $version = trim((string) $this->config->get('firecrawl_api_version', 'v1'), '/');
        $url = $this->base() . '/' . $version . '/crawl/' . rawurlencode($id);

        for ($i = 0; $i < 3; $i++) {
            try {
                $response = Http::timeout(20)->withHeaders($this->headers())->acceptJson()->get($url);
            } catch (ConnectionException) {
                throw new AiException('Firecrawl crawl status could not be read.', 'connection', true);
            }

            if (!$response->successful()) {
                throw new AiException('Firecrawl crawl failed.', 'provider', true);
            }

            $json = $response->json();
            if (!is_array($json)) {
                throw new AiException('Firecrawl crawl status was invalid.', 'invalid_response', true);
            }

            $status = (string) ($json['status'] ?? '');
            if ($status === '' || $status === 'completed' || isset($json['data'])) {
                return $json;
            }

            usleep(200000);
        }

        throw new AiException('Firecrawl crawl timed out.', 'timeout', true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{url: string, title: string, headings: array<int, string>, markdown: string, metadata: array<string, mixed>}
     */
    private function normalizePage(array $data, string $fallbackUrl): array
    {
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $source = (string) ($metadata['sourceURL'] ?? $metadata['url'] ?? $data['url'] ?? $fallbackUrl);
        try {
            $source = UrlSafety::normalize($source);
        } catch (AiException) {
            throw new AiException('Firecrawl returned a page from a blocked URL.', 'unsafe_url');
        }

        $markdown = (string) ($data['markdown'] ?? $data['content'] ?? '');
        $limit = max(500, (int) $this->config->get('max_content_chars', 12000));
        if (mb_strlen($markdown) > $limit) {
            $markdown = mb_substr($markdown, 0, $limit);
        }

        preg_match_all('/^#{1,3}\s+(.+)$/m', $markdown, $headings);

        return [
            'url' => $source,
            'title' => (string) ($metadata['title'] ?? $data['title'] ?? ''),
            'headings' => array_values(array_slice($headings[1] ?? [], 0, 12)),
            'markdown' => trim($markdown),
            'metadata' => [
                'title' => (string) ($metadata['title'] ?? ''),
                'description' => (string) ($metadata['description'] ?? ''),
                'sourceURL' => $source,
            ],
        ];
    }

    private function base(?string $override = null): string
    {
        $base = trim((string) ($override ?: $this->config->get('firecrawl_base_url')));
        if ($base === '') {
            throw new AiException('Firecrawl base URL is not configured.', 'not_configured');
        }

        return UrlSafety::normalizeServiceEndpoint($base);
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $apiKey = null): array
    {
        $key = $apiKey !== null ? trim($apiKey) : trim((string) $this->config->get('firecrawl_api_key'));
        if ($key === '') {
            return [];
        }

        return [
            'Authorization' => 'Bearer ' . $key,
        ];
    }
}
