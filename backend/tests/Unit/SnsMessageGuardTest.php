<?php

namespace Tests\Unit;

use App\Services\Ses\SnsMessageGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\TestCase;

class SnsMessageGuardTest extends TestCase
{
    public function test_subscription_url_must_be_https_on_amazonaws(): void
    {
        $guard = new SnsMessageGuard();

        $guard->assertAwsHttpsUrl('https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription');

        $this->expectException(AuthorizationException::class);
        $guard->assertAwsHttpsUrl('https://evil.example/sns.amazonaws.com');
    }

    public function test_http_and_lookalike_hosts_are_rejected(): void
    {
        $guard = new SnsMessageGuard();

        foreach ([
            'http://sns.us-east-1.amazonaws.com/confirm',
            'https://amazonaws.com.evil.test/confirm',
            'https://attacker.amazonaws.com/confirm',
            'https://169.254.169.254/latest/meta-data',
        ] as $url) {
            try {
                $guard->assertAwsHttpsUrl($url);
                $this->fail("Expected rejection for {$url}");
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_rejects_notification_before_downloading_a_non_sns_certificate(): void
    {
        $guard = new SnsMessageGuard();

        $this->expectException(AuthorizationException::class);
        $guard->parseAndValidate((string) json_encode([
            'Type' => 'Notification',
            'MessageId' => 'example-id',
            'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:ses-events',
            'Message' => '{}',
            'Timestamp' => '2020-01-01T00:00:00.000Z',
            'SignatureVersion' => '2',
            'Signature' => base64_encode('not-a-real-signature'),
            'SigningCertURL' => 'https://evil.example/cert.pem',
        ]));
    }
}
