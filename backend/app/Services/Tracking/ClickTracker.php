<?php

namespace App\Services\Tracking;

class ClickTracker
{
    public function wrapHtmlLinks(string $html, string $token): string
    {
        $rewritten = preg_replace_callback(
            '/\bhref=(["\'])(https?:\/\/[^"\']+)\1/i',
            function (array $matches) use ($token) {
                $url = $matches[2];
                if (
                    str_contains($url, '/public/unsubscribe/')
                    || str_contains($url, '/public/track/')
                ) {
                    return $matches[0];
                }

                $tracked = $this->signedUrl($token, $url);

                return 'href=' . $matches[1] . $tracked . $matches[1];
            },
            $html
        );

        return $rewritten ?? $html;
    }

    public function signedUrl(string $token, string $url): string
    {
        $payload = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $token . '|' . $url, $this->key());
        $base = rtrim((string) config('app.url'), '/');

        return $base . '/api/public/track/click/' . $token
            . '?u=' . rawurlencode($payload)
            . '&s=' . $signature;
    }

    public function verify(string $token, string $payload, string $signature): ?string
    {
        $url = $this->decodePayload($payload);
        if ($url === null || !preg_match('#\Ahttps?://#i', $url)) {
            return null;
        }

        $expected = hash_hmac('sha256', $token . '|' . $url, $this->key());
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        return $url;
    }

    private function decodePayload(string $payload): ?string
    {
        $b64 = strtr($payload, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad !== 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $url = base64_decode($b64, true);

        return is_string($url) ? $url : null;
    }

    private function key(): string
    {
        return (string) config('app.key');
    }
}
