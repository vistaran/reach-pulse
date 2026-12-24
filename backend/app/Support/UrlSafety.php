<?php

namespace App\Support;

use App\Exceptions\AiException;

class UrlSafety
{
    /**
     * Public http(s) URL only. Blocks localhost, private networks, and metadata hosts.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new AiException('URL is empty.', 'unsafe_url');
        }

        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . $url;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            throw new AiException('URL is invalid.', 'unsafe_url');
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new AiException('Only http and https URLs can be researched.', 'unsafe_url');
        }

        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new AiException('URLs with embedded credentials are blocked.', 'unsafe_url');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!in_array((int) $port, [80, 443], true)) {
            throw new AiException('Only ports 80 and 443 can be researched.', 'unsafe_url');
        }

        $host = strtolower($parts['host']);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        self::assertPublicHost($host);

        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $scheme . '://' . $host . ($port === 80 || $port === 443 ? '' : ':' . $port) . $path . $query;
    }

    /**
     * Admin-configured service endpoint. Private hosts are allowed so a local SearXNG can be used.
     * Cloud metadata addresses stay blocked.
     */
    public static function normalizeServiceEndpoint(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
            throw new AiException('Service URL must start with http:// or https://.', 'unsafe_url');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
            throw new AiException('Service URL is invalid.', 'unsafe_url');
        }

        $host = strtolower($parts['host']);
        if (self::isMetadataHost($host) || self::isMetadataIp($host)) {
            throw new AiException('That service URL points at a metadata endpoint.', 'unsafe_url');
        }

        return rtrim($url, '/');
    }

    public static function assertPublicHost(string $host): void
    {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || str_ends_with($host, '.home.arpa')) {
            throw new AiException('Internal hostnames cannot be researched.', 'unsafe_url');
        }

        if (preg_match('/^\d+$/', $host) || str_contains($host, '%')) {
            throw new AiException('This URL format is blocked.', 'unsafe_url');
        }

        if (self::isMetadataHost($host)) {
            throw new AiException('Metadata endpoints cannot be researched.', 'unsafe_url');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            self::assertPublicIp($host);
            return;
        }

        $records = @gethostbynamel($host);
        if (!is_array($records) || $records === []) {
            throw new AiException('Could not resolve the website host.', 'unsafe_url');
        }

        foreach ($records as $ip) {
            self::assertPublicIp($ip);
        }
    }

    private static function assertPublicIp(string $ip): void
    {
        if (self::isMetadataIp($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new AiException('Private or reserved addresses cannot be researched.', 'unsafe_url');
        }
    }

    private static function isMetadataHost(string $host): bool
    {
        return $host === 'metadata.google.internal' || str_ends_with($host, '.metadata.google.internal');
    }

    private static function isMetadataIp(string $host): bool
    {
        return $host === '169.254.169.254' || $host === 'fd00:ec2::254';
    }
}
