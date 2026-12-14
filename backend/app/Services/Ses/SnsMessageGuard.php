<?php

namespace App\Services\Ses;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;

class SnsMessageGuard
{
    /**
     * Validate an SNS POST body and return the message fields.
     * SignatureVersion 1 uses SHA1 and version 2 uses SHA256, matching AWS SNS.
     *
     * @return array<string, mixed>
     */
    public function parseAndValidate(string $rawBody): array
    {
        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            throw new AuthorizationException('Invalid SNS message.');
        }

        foreach (['Type', 'MessageId', 'TopicArn', 'Message', 'Timestamp', 'Signature', 'SignatureVersion', 'SigningCertURL'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || $data[$field] === '') {
                throw new AuthorizationException('Invalid SNS message.');
            }
        }

        $this->assertSnsHttpsUrl($data['SigningCertURL']);

        $topic = config('ses.sns_topic_arn');
        if (is_string($topic) && $topic !== '' && $data['TopicArn'] !== $topic) {
            throw new AuthorizationException('Unexpected SNS topic.');
        }

        $algo = match ($data['SignatureVersion']) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        if ($algo === null) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        $signature = base64_decode($data['Signature'], true);
        if ($signature === false) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        $certificate = $this->downloadCertificate($data['SigningCertURL']);
        $publicKey = openssl_pkey_get_public($certificate);
        if ($publicKey === false) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        $verified = openssl_verify($this->stringToSign($data), $signature, $publicKey, $algo);
        if ($verified !== 1) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        return $data;
    }

    public function confirmSubscription(string $subscribeUrl): void
    {
        $this->assertSnsHttpsUrl($subscribeUrl);
        Http::withOptions(['allow_redirects' => false])->timeout(5)->get($subscribeUrl);
    }

    public function assertAwsHttpsUrl(string $url): void
    {
        $this->assertSnsHttpsUrl($url);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function stringToSign(array $data): string
    {
        $keys = $data['Type'] === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        $stringToSign = '';
        foreach ($keys as $key) {
            if ($key === 'Subject' && !isset($data['Subject'])) {
                continue;
            }
            if (!isset($data[$key]) || !is_string($data[$key])) {
                throw new AuthorizationException('Invalid SNS message.');
            }
            $stringToSign .= $key . "\n" . $data[$key] . "\n";
        }

        return $stringToSign;
    }

    private function downloadCertificate(string $url): string
    {
        $response = Http::withOptions(['allow_redirects' => false])
            ->timeout(5)
            ->get($url);

        if (!$response->successful()) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        $body = $response->body();
        if (!str_contains($body, 'BEGIN CERTIFICATE')) {
            throw new AuthorizationException('Invalid SNS signature.');
        }

        return $body;
    }

    private function assertSnsHttpsUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        $validHost = preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', $host) === 1;
        if ($scheme !== 'https' || !$validHost) {
            throw new AuthorizationException('Refusing non-AWS subscription URL.');
        }
    }
}
