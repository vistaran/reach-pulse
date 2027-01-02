<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignAttachment;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Services\Ses\SesService;
use App\Services\TemplateRenderService;
use App\Services\Tracking\ClickTracker;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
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

    public function handle(SesService $sesService, TemplateRenderService $renderer, ClickTracker $clicks): void
    {
        $campaign = Campaign::with(['senderIdentity.awsSesAccount'])->find($this->campaignId);
        $recipient = CampaignRecipient::with('contact')->find($this->recipientId);

        if (!$campaign || !$recipient) {
            return;
        }

        if (in_array($campaign->status, ['paused', 'cancelled', 'failed', 'completed'], true)) {
            return;
        }

        if (!$this->claimQueuedRecipient($recipient)) {
            return; // Idempotency: already processed or claimed by another worker
        }

        $campaign->refresh();
        if (in_array($campaign->status, ['paused', 'cancelled', 'failed', 'completed'], true)) {
            $this->restoreQueuedClaim($recipient);

            return;
        }

        if (Suppression::isSuppressed($recipient->email)) {
            $recipient->update(['status' => 'skipped']);
            $this->markDraft($recipient, 'skipped');
            $this->maybeCompleteCampaign($campaign);

            return;
        }

        if ($campaign->status === 'queued') {
            $campaign->update(['status' => 'sending']);
        }

        $sender = $campaign->senderIdentity;
        if (!$sender || !$sender->awsSesAccount) {
            $recipient->update([
                'status' => 'failed',
                'bounce_reason' => 'Sender identity or AWS SES account is missing.',
            ]);
            $this->maybeCompleteCampaign($campaign);

            return;
        }
        $sesAccount = $sender->awsSesAccount;
        $contact = $recipient->contact ?? new Contact(['email' => $recipient->email]);

        $appUrl = rtrim((string) config('app.url'), '/');
        $unsubscribeUrl = "{$appUrl}/api/public/unsubscribe/{$recipient->tracking_token}";
        $openPixelUrl = "{$appUrl}/api/public/track/open/{$recipient->tracking_token}";

        $subjectSource = $recipient->subject_override ?: $campaign->subject;
        $htmlSource = $recipient->html_override ?: $campaign->html_content;
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $renderer->render($subjectSource, $contact, null, false)));
        $html = $renderer->render($htmlSource, $contact, $unsubscribeUrl, true);
        $html = $clicks->wrapHtmlLinks($html, $recipient->tracking_token);
        $html .= "<img src=\"{$openPixelUrl}\" width=\"1\" height=\"1\" alt=\"\" style=\"display:none;\" />";
        if ($recipient->html_override) {
            $textHtml = $renderer->render($htmlSource, $contact, $unsubscribeUrl, false);
            $text = trim(html_entity_decode(strip_tags($textHtml)));
        } elseif ($campaign->plain_text_content) {
            $text = $renderer->render($campaign->plain_text_content, $contact, $unsubscribeUrl, false);
        } else {
            $textHtml = $renderer->render($htmlSource, $contact, $unsubscribeUrl, false);
            $text = trim(html_entity_decode(strip_tags($textHtml)));
        }

        if (!$this->reserveDailySendSlot($sender)) {
            $this->restoreQueuedClaim($recipient);
            Campaign::query()
                ->whereKey($campaign->id)
                ->whereIn('status', ['queued', 'sending'])
                ->update([
                    'status' => 'paused',
                    'pause_reason' => 'Paused: sender daily limit reached. Launch again after the daily reset.',
                ]);

            return;
        }

        $attachments = CampaignAttachment::query()
            ->where('campaign_id', $campaign->id)
            ->where(function ($q) use ($recipient) {
                $q->where(function ($shared) {
                    $shared->whereNull('campaign_email_draft_id')
                        ->whereNull('contact_id');
                });
                if ($recipient->ai_draft_id) {
                    $q->orWhere('campaign_email_draft_id', $recipient->ai_draft_id);
                }
                if ($recipient->contact_id) {
                    $q->orWhere('contact_id', $recipient->contact_id);
                }
            })
            ->orderBy('id')
            ->get()
            ->all();

        try {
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
                tags: ['campaign_id' => $campaign->id, 'recipient_id' => $recipient->id],
                attachments: $attachments,
                cc: $campaign->cc_emails ?? []
            );
        } catch (\Throwable $exception) {
            $this->restoreQueuedClaim($recipient);
            throw $exception;
        }

        if ($result['success']) {
            $campaign->increment('attempted_count');

            $recipient->update([
                'status' => 'sent',
                'ses_message_id' => $result['message_id'],
                'sent_at' => now(),
            ]);

            $campaign->increment('sent_count');
            $this->markDraft($recipient, 'sent');

            CampaignEvent::create([
                'campaign_id' => $campaign->id,
                'campaign_recipient_id' => $recipient->id,
                'event_type' => 'send',
                'ses_message_id' => $result['message_id'],
                'occurred_at' => now(),
            ]);
        } else {
            $this->releaseDailySendSlot($sender);

            if (!empty($result['is_transient']) && $this->attempts() < $this->tries) {
                $this->restoreQueuedClaim($recipient);
                $this->release($this->backoff[$this->attempts() - 1] ?? 60);
                return;
            }

            $campaign->increment('attempted_count');

            $recipient->update([
                'status' => 'failed',
                'bounce_reason' => $result['error_message'] ?? 'SES send failed',
            ]);
            $this->markDraft($recipient, 'send_failed');
        }

        $this->maybeCompleteCampaign($campaign);
    }

    public function failed(?\Throwable $exception): void
    {
        CampaignRecipient::query()
            ->whereKey($this->recipientId)
            ->where('status', 'pending')
            ->update(['status' => 'queued']);
    }

    /**
     * Mark the campaign completed once nothing is left queued.
     * Skipped or failed recipients must still reach this check, including
     * while the campaign is still queued and no message was sent.
     */
    private function maybeCompleteCampaign(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status, ['queued', 'sending'], true)) {
                return;
            }

            $remaining = CampaignRecipient::where('campaign_id', $locked->id)
                ->whereIn('status', ['queued', 'pending'])
                ->exists();

            if (!$remaining) {
                $locked->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
            }
        });
    }

    private function reserveDailySendSlot(SenderIdentity $sender): bool
    {
        return DB::transaction(function () use ($sender) {
            $locked = SenderIdentity::query()->whereKey($sender->id)->lockForUpdate()->first();
            if (!$locked) {
                return false;
            }

            $today = now()->toDateString();
            $resetDate = $locked->daily_sent_reset_date?->toDateString();
            if ($resetDate !== $today) {
                $locked->daily_sent = 0;
                $locked->daily_sent_reset_date = $today;
            }

            if ($locked->daily_sent >= $locked->daily_limit) {
                $locked->save();

                return false;
            }

            $locked->daily_sent++;
            $locked->save();

            return true;
        });
    }

    private function claimQueuedRecipient(CampaignRecipient $recipient): bool
    {
        $claimed = CampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', 'queued')
            ->update(['status' => 'pending']);

        if ($claimed !== 1) {
            return false;
        }

        $recipient->status = 'pending';

        return true;
    }

    private function restoreQueuedClaim(CampaignRecipient $recipient): void
    {
        CampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', 'pending')
            ->update(['status' => 'queued']);

        $recipient->status = 'queued';
    }

    private function markDraft(CampaignRecipient $recipient, string $status): void
    {
        if ($recipient->ai_draft_id) {
            CampaignEmailDraft::query()->whereKey($recipient->ai_draft_id)->update(['status' => $status]);
        }
    }

    private function releaseDailySendSlot(SenderIdentity $sender): void
    {
        SenderIdentity::query()
            ->whereKey($sender->id)
            ->where('daily_sent', '>', 0)
            ->decrement('daily_sent');
    }
}
