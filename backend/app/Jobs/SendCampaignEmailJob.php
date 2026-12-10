<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use App\Services\Ses\SesService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendCampaignEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;
    public array $backoff = [30, 120, 300, 900];

    public function __construct(
        public int $campaignId,
        public int $recipientId
    ) {}

    public function handle(SesService $sesService): void
    {
        $campaign = Campaign::with(['senderIdentity.awsSesAccount'])->find($this->campaignId);
        $recipient = CampaignRecipient::with('contact')->find($this->recipientId);

        if (!$campaign || !$recipient) {
            return;
        }

        if (in_array($campaign->status, ['paused', 'cancelled', 'failed'], true)) {
            return;
        }

        if ($recipient->status !== 'queued') {
            return; // Idempotency: already processed
        }

        if (Suppression::isSuppressed($recipient->email)) {
            $recipient->update(['status' => 'skipped']);
            return;
        }

        if ($campaign->status === 'queued') {
            $campaign->update(['status' => 'sending']);
        }

        $sender = $campaign->senderIdentity;
        $sesAccount = $sender->awsSesAccount;
        $contact = $recipient->contact;

        $appUrl = rtrim(config('app.url'), '/');
        $unsubscribeUrl = "{$appUrl}/api/public/unsubscribe/{$recipient->tracking_token}";
        $openPixelUrl = "{$appUrl}/api/public/track/open/{$recipient->tracking_token}";

        $variables = [
            'first_name' => $contact?->first_name ?? '',
            'last_name' => $contact?->last_name ?? '',
            'email' => $recipient->email,
            'company' => $contact?->company ?? '',
            'job_title' => $contact?->job_title ?? '',
            'website' => $contact?->website ?? '',
            'unsubscribe_url' => $unsubscribeUrl,
        ];

        if (is_array($contact?->custom_fields)) {
            foreach ($contact->custom_fields as $key => $value) {
                if (is_scalar($value)) {
                    $variables[$key] = (string) $value;
                }
            }
        }

        $renderVars = function (string $content) use ($variables): string {
            return preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_]+)\s*(?:\|\s*default:\s*["\']([^"\']*)["\'])?\s*\}\}/',
                function ($matches) use ($variables) {
                    $key = $matches[1];
                    $fallback = $matches[2] ?? '';
                    $val = $variables[$key] ?? '';
                    return $val !== '' ? $val : $fallback;
                },
                $content
            );
        };

        $subject = $renderVars($campaign->subject);
        $html = $renderVars($campaign->html_content);
        $text = $renderVars($campaign->plain_text_content ?? strip_tags($html));

        if (!str_contains($html, $unsubscribeUrl)) {
            $companyName = config('ses.company_name', 'Vistaran Technologies');
            $companyAddress = config('ses.company_address', '');
            $html .= "<div style=\"margin-top:32px;padding-top:16px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;text-align:center;\">"
                . "<p>{$companyName} &bull; {$companyAddress}</p>"
                . "<p><a href=\"{$unsubscribeUrl}\" style=\"color:#4b5563;text-decoration:underline;\">Unsubscribe</a></p>"
                . "</div>";
        }

        $html .= "<img src=\"{$openPixelUrl}\" width=\"1\" height=\"1\" alt=\"\" style=\"display:none;\" />";

        $campaign->increment('attempted_count');

        $result = $sesService->sendEmail(
            account: $sesAccount,
            fromEmail: $sender->email,
            fromName: $sender->display_name,
            toEmail: $recipient->email,
            subject: $subject,
            htmlBody: $html,
            textBody: $text,
            replyTo: $campaign->reply_to_email ?: $sender->reply_to_email,
            unsubscribeUrl: $unsubscribeUrl,
            tags: ['campaign_id' => $campaign->id, 'recipient_id' => $recipient->id]
        );

        if ($result['success']) {
            $recipient->update([
                'status' => 'sent',
                'ses_message_id' => $result['message_id'],
                'sent_at' => now(),
            ]);

            $campaign->increment('sent_count');
            $sender->increment('daily_sent');

            CampaignEvent::create([
                'campaign_id' => $campaign->id,
                'campaign_recipient_id' => $recipient->id,
                'event_type' => 'send',
                'ses_message_id' => $result['message_id'],
                'occurred_at' => now(),
            ]);
        } else {
            if (!empty($result['is_transient']) && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 60);
                return;
            }

            $recipient->update([
                'status' => 'failed',
                'bounce_reason' => $result['error_message'] ?? 'SES send failed',
            ]);
        }

        // Mark campaign completed if no queued recipients remain
        $remaining = CampaignRecipient::where('campaign_id', $campaign->id)
            ->where('status', 'queued')
            ->exists();

        if (!$remaining && $campaign->fresh()->status === 'sending') {
            $campaign->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }
    }
}
