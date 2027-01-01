<?php

namespace App\Services\Ses;

use App\Models\AwsSesAccount;
use App\Models\CampaignAttachment;
use Aws\SesV2\SesV2Client;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class SesService
{
    protected function makeClient(AwsSesAccount $account): SesV2Client
    {
        $config = [
            'version' => 'latest',
            'region' => $account->region ?: config('ses.default_region', 'us-east-1'),
        ];

        if ($account->access_key_id && $account->secret_access_key) {
            $config['credentials'] = [
                'key' => $account->access_key_id,
                'secret' => $account->secret_access_key,
            ];
        }

        return new SesV2Client($config);
    }

    public function isMockMode(): bool
    {
        return (bool) config('ses.mock_mode', true);
    }

    /**
     * Send an email via Amazon SES v2 API (or explicit mock mode).
     */
    public function sendEmail(
        AwsSesAccount $account,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $htmlBody,
        string $textBody,
        ?string $replyTo = null,
        ?string $unsubscribeUrl = null,
        array $tags = [],
        array $attachments = [],
        array $cc = []
    ): array {
        $ccEmails = array_values(array_unique(array_filter(
            array_map(fn ($e) => strtolower(trim((string) $e)), $cc),
            fn ($e) => $e !== '' && $e !== strtolower(trim($toEmail)) && filter_var($e, FILTER_VALIDATE_EMAIL)
        )));

        if ($this->isMockMode()) {
            $mockMessageId = 'mock-ses-' . Str::uuid();
            Log::info('[SES MOCK MODE] Email simulated', [
                'to' => $toEmail,
                'cc' => $ccEmails,
                'from' => "{$fromName} <{$fromEmail}>",
                'subject' => $subject,
                'message_id' => $mockMessageId,
                'attachments_count' => count($attachments),
            ]);

            return [
                'success' => true,
                'mock' => true,
                'message_id' => $mockMessageId,
            ];
        }

        $client = $this->makeClient($account);

        $headers = [];
        if ($unsubscribeUrl) {
            $headers[] = ['Name' => 'List-Unsubscribe', 'Value' => "<{$unsubscribeUrl}>"];
            $headers[] = ['Name' => 'List-Unsubscribe-Post', 'Value' => 'List-Unsubscribe=One-Click'];
        }

        if (!empty($attachments)) {
            $mime = (new Email())
                ->from(new Address($fromEmail, $fromName))
                ->to($toEmail)
                ->subject($subject)
                ->html($htmlBody)
                ->text($textBody);

            if ($replyTo) {
                $mime->replyTo($replyTo);
            }
            if ($ccEmails !== []) {
                $mime->cc(...$ccEmails);
            }
            if ($unsubscribeUrl) {
                $mime->getHeaders()->addTextHeader('List-Unsubscribe', "<{$unsubscribeUrl}>");
                $mime->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }

            foreach ($attachments as $attachment) {
                if ($attachment instanceof CampaignAttachment) {
                    $disk = Storage::disk($attachment->disk);
                    if ($disk->exists($attachment->path)) {
                        $mime->attach($disk->get($attachment->path), $attachment->original_name, $attachment->mime_type);
                    }
                } elseif (is_array($attachment) && isset($attachment['content'], $attachment['name'])) {
                    $mime->attach($attachment['content'], $attachment['name'], $attachment['mime_type'] ?? 'application/octet-stream');
                }
            }

            $destination = [
                'ToAddresses' => [$toEmail],
            ];
            if ($ccEmails !== []) {
                $destination['CcAddresses'] = $ccEmails;
            }

            $params = [
                'FromEmailAddress' => "{$fromName} <{$fromEmail}>",
                'Destination' => $destination,
                'Content' => [
                    'Raw' => [
                        'Data' => $mime->toString(),
                    ],
                ],
            ];
        } else {
            $destination = [
                'ToAddresses' => [$toEmail],
            ];
            if ($ccEmails !== []) {
                $destination['CcAddresses'] = $ccEmails;
            }

            $params = [
                'FromEmailAddress' => "{$fromName} <{$fromEmail}>",
                'Destination' => $destination,
                'Content' => [
                    'Simple' => [
                        'Subject' => [
                            'Data' => $subject,
                            'Charset' => 'UTF-8',
                        ],
                        'Body' => [
                            'Html' => [
                                'Data' => $htmlBody,
                                'Charset' => 'UTF-8',
                            ],
                            'Text' => [
                                'Data' => $textBody,
                                'Charset' => 'UTF-8',
                            ],
                        ],
                        'Headers' => $headers,
                    ],
                ],
            ];

            if ($replyTo) {
                $params['ReplyToAddresses'] = [$replyTo];
            }
        }

        if ($account->configuration_set) {
            $params['ConfigurationSetName'] = $account->configuration_set;
        }

        if (!empty($tags)) {
            $params['EmailTags'] = collect($tags)->map(fn ($v, $k) => [
                'Name' => (string) $k,
                'Value' => (string) $v,
            ])->values()->all();
        }

        try {
            $result = $client->sendEmail($params);

            return [
                'success' => true,
                'mock' => false,
                'message_id' => $result->get('MessageId'),
            ];
        } catch (AwsException $e) {
            Log::error('AWS SES v2 sendEmail failed', [
                'error' => $e->getAwsErrorMessage() ?? $e->getMessage(),
                'code' => $e->getAwsErrorCode(),
                'to' => $toEmail,
            ]);

            return [
                'success' => false,
                'mock' => false,
                'error_code' => $e->getAwsErrorCode(),
                'error_message' => $e->getAwsErrorMessage() ?? $e->getMessage(),
                'is_transient' => in_array($e->getAwsErrorCode(), ['Throttling', 'TooManyRequestsException', 'ServiceUnavailableException'], true),
            ];
        }
    }

    /**
     * Verify an email identity in AWS SES v2.
     */
    public function verifyEmailIdentity(AwsSesAccount $account, string $email): array
    {
        if ($this->isMockMode()) {
            return [
                'success' => true,
                'mock' => true,
                'verification_status' => 'pending',
                'message' => 'Mock mode: verification simulated.',
            ];
        }

        try {
            $client = $this->makeClient($account);
            $result = $client->createEmailIdentity([
                'EmailIdentity' => $email,
            ]);

            $rawDkim = strtoupper($result->get('DkimAttributes')['Status'] ?? 'PENDING');
            $dkimStatus = match ($rawDkim) {
                'SUCCESS' => 'verified',
                'FAILED', 'TEMPORARY_FAILURE' => 'failed',
                default => 'pending',
            };

            return [
                'success' => true,
                'mock' => false,
                'verification_status' => $result->get('VerifiedForSendingStatus') ? 'verified' : 'pending',
                'dkim_status' => $dkimStatus,
            ];
        } catch (AwsException $e) {
            return [
                'success' => false,
                'error_message' => $e->getAwsErrorMessage() ?? $e->getMessage(),
            ];
        }
    }

    /**
     * Check identity verification status in AWS SES v2.
     */
    public function getIdentityStatus(AwsSesAccount $account, string $identity): array
    {
        if ($this->isMockMode()) {
            return [
                'success' => true,
                'mock' => true,
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
            ];
        }

        try {
            $client = $this->makeClient($account);
            $result = $client->getEmailIdentity([
                'EmailIdentity' => $identity,
            ]);

            $rawDkim = strtoupper($result->get('DkimAttributes')['Status'] ?? 'PENDING');
            $dkimStatus = match ($rawDkim) {
                'SUCCESS' => 'verified',
                'FAILED', 'TEMPORARY_FAILURE' => 'failed',
                default => 'pending',
            };

            return [
                'success' => true,
                'mock' => false,
                'verification_status' => $result->get('VerifiedForSendingStatus') ? 'verified' : 'pending',
                'dkim_status' => $dkimStatus,
                'dkim_tokens' => $result->get('DkimAttributes')['Tokens'] ?? [],
            ];
        } catch (AwsException $e) {
            return [
                'success' => false,
                'error_message' => $e->getAwsErrorMessage() ?? $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch AWS SES account sending quotas & status.
     */
    public function getAccountDetails(AwsSesAccount $account): array
    {
        if ($this->isMockMode()) {
            return [
                'success' => true,
                'mock' => true,
                'production_access' => $account->production_access,
                'sending_enabled' => $account->sending_enabled,
                'daily_quota' => $account->daily_quota,
                'max_send_rate' => $account->max_send_rate,
                'sent_last_24_hours' => $account->sent_last_24_hours,
            ];
        }

        try {
            $client = $this->makeClient($account);
            $result = $client->getAccount();
            $quota = $result->get('SendQuota') ?? [];

            return [
                'success' => true,
                'mock' => false,
                'production_access' => (bool) $result->get('ProductionAccessEnabled'),
                'sending_enabled' => (bool) $result->get('SendingEnabled'),
                'daily_quota' => (int) ($quota['Max24HourSend'] ?? 200),
                'max_send_rate' => (int) ($quota['MaxSendRate'] ?? 1),
                'sent_last_24_hours' => (int) ($quota['SentLast24Hours'] ?? 0),
            ];
        } catch (AwsException $e) {
            return [
                'success' => false,
                'error_message' => $e->getAwsErrorMessage() ?? $e->getMessage(),
            ];
        }
    }
}
