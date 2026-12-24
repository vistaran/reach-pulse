<?php

namespace Tests\Unit;

use App\Exceptions\AiException;
use App\Services\Research\FirecrawlService;
use App\Services\Research\SearxngService;
use App\Support\JsonResponseParser;
use App\Support\UrlSafety;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiInfrastructureTest extends TestCase
{
    public function test_url_safety_blocks_internal_targets_and_allows_public_addresses(): void
    {
        $this->expectException(AiException::class);
        UrlSafety::normalize('http://127.0.0.1/secret');
    }

    public function test_url_safety_blocks_private_ranges_metadata_and_odd_ports(): void
    {
        foreach (['http://10.1.1.1', 'http://169.254.169.254/latest/meta-data', 'https://example.com:8080', 'http://localhost/admin', 'https://user:pass@example.com'] as $url) {
            try {
                UrlSafety::normalize($url);
                $this->fail($url . ' should have been blocked.');
            } catch (AiException $exception) {
                $this->assertSame('unsafe_url', $exception->kind);
            }
        }

        $this->assertSame('https://1.1.1.1/', UrlSafety::normalize('https://1.1.1.1'));
    }

    public function test_json_parser_reads_fenced_json(): void
    {
        $parsed = JsonResponseParser::parse("```json\n{\"status\":\"approved\"}\n```");
        $this->assertSame('approved', $parsed['status']);
    }

    public function test_firecrawl_scrape_crawl_and_auth_failures_are_mocked(): void
    {
        $mode = 'ok';
        Http::fake(function ($request) use (&$mode) {
            if ($mode === 'auth') {
                return Http::response(['error' => 'no'], 401);
            }

            $url = $request->url();
            if (str_contains($url, '/crawl')) {
                return Http::response([
                    'success' => true,
                    'status' => 'completed',
                    'data' => [[
                        'markdown' => 'Services page',
                        'metadata' => ['title' => 'Services', 'sourceURL' => 'https://example.com/services'],
                    ]],
                ], 200);
            }
            if (str_contains($url, '/map')) {
                return Http::response(['links' => ['https://example.com/about']], 200);
            }

            return Http::response([
                'success' => true,
                'data' => [
                    'markdown' => "# About\nFreight services",
                    'metadata' => ['title' => 'About', 'sourceURL' => 'https://example.com/about'],
                ],
            ], 200);
        });

        if (@gethostbyname('example.com') === 'example.com') {
            $this->markTestSkipped('DNS is unavailable for example.com.');
        }

        $firecrawl = app(FirecrawlService::class);
        $page = $firecrawl->scrape('https://example.com/about');
        $this->assertStringContainsString('Freight services', $page['markdown']);
        $this->assertSame('https://example.com/about', $page['url']);

        $pages = $firecrawl->crawl('https://example.com', 2, 1);
        $this->assertSame('https://example.com/services', $pages[0]['url']);
        $this->assertSame(['https://example.com/about'], $firecrawl->discover('https://example.com', 3));

        $mode = 'auth';
        try {
            $firecrawl->scrape('https://example.com');
            $this->fail('Authentication failure should throw.');
        } catch (AiException $exception) {
            $this->assertSame('auth', $exception->kind);
            $this->assertStringNotContainsString('test-firecrawl-key', $exception->getMessage());
        }
    }

    public function test_firecrawl_connection_probe_reports_success_without_secrets(): void
    {
        Http::fake([
            'https://firecrawl.test/' => Http::response('ok', 200),
            'https://firecrawl.test/v1/scrape' => Http::response(['success' => true, 'data' => []], 200),
        ]);

        $result = app(FirecrawlService::class)->probe();
        $this->assertTrue($result['ok']);
        $this->assertSame('v1', $result['api_version']);
        $this->assertStringNotContainsString('test-firecrawl-key', json_encode($result));
    }

    public function test_searxng_returns_empty_when_unconfigured_and_parses_when_configured(): void
    {
        $this->assertSame([], app(SearxngService::class)->search('Acme'));

        config(['ai.searxng.base_url' => 'https://search.test']);
        Http::fake([
            'https://search.test/search*' => Http::response([
                'results' => [
                    ['url' => 'https://example.com', 'title' => 'Example', 'content' => 'Official site'],
                    ['url' => 'http://127.0.0.1/secret', 'title' => 'Local', 'content' => 'hidden'],
                ],
            ], 200),
        ]);

        if (@gethostbyname('example.com') === 'example.com') {
            $this->markTestSkipped('DNS is unavailable for example.com.');
        }

        $results = app(SearxngService::class)->search('Example');
        $this->assertCount(1, $results);
        $this->assertSame('https://example.com/', $results[0]['url']);
    }
}
