<?php

namespace App\Services\Ai;

use App\Exceptions\AiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

trait SendsAiHttpRequests
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function postJson(string $url, array $payload, array $headers, int $timeout, int $tries): array
    {
        $attempt = 0;
        $lastKind = 'provider';

        while ($attempt < max(1, $tries)) {
            $attempt++;
            try {
                $response = Http::timeout($timeout)
                    ->acceptJson()
                    ->withHeaders($headers)
                    ->asJson()
                    ->post($url, $payload);
            } catch (ConnectionException) {
                $lastKind = 'connection';
                if ($attempt >= $tries) {
                    throw new AiException('AI provider connection failed.', 'connection', true);
                }
                usleep(150000 * $attempt);
                continue;
            }

            if (in_array($response->status(), [401, 403], true)) {
                throw new AiException('AI provider rejected the API key.', 'auth');
            }

            if ($response->status() === 429 || $response->serverError()) {
                $lastKind = $response->status() === 429 ? 'rate_limit' : 'provider';
                if ($attempt >= $tries) {
                    throw new AiException(
                        $response->status() === 429 ? 'AI provider rate limit reached.' : 'AI provider returned an error.',
                        $lastKind,
                        true,
                        30
                    );
                }
                usleep(150000 * $attempt);
                continue;
            }

            if (!$response->successful()) {
                throw new AiException('AI provider rejected the request.', 'provider');
            }

            $json = $response->json();
            if (!is_array($json)) {
                throw new AiException('AI provider returned an invalid response.', 'invalid_response', true);
            }

            return $json;
        }

        throw new AiException('AI provider request failed.', $lastKind, true);
    }
}
