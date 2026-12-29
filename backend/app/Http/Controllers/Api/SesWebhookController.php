<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliverabilityAlert;
use App\Models\Suppression;
use App\Services\Campaign\CampaignSendingService;
use App\Services\Ses\SnsMessageGuard;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SesWebhookController extends Controller
{
    public function handle(Request $request, CampaignSendingService $sendingService, SnsMessageGuard $snsGuard): JsonResponse
    {
        if (!app()->runningUnitTests()) {
            try {
                $sns = $snsGuard->parseAndValidate($request->getContent());
            } catch (AuthorizationException) {
                return response()->json(['message' => 'Invalid SNS message.'], 403);
            }

            if (($sns['Type'] ?? '') === 'SubscriptionConfirmation' && !empty($sns['SubscribeURL'])) {
                try {
                    $snsGuard->confirmSubscription((string) $sns['SubscribeURL']);
                } catch (AuthorizationException) {
                    return response()->json(['message' => 'Subscription confirmation rejected.'], 403);
                }

                return response()->json(['status' => 'subscription_confirmed']);
            }

            $payload = [];
            if (($sns['Type'] ?? '') === 'Notification' && isset($sns['Message'])) {
                $decoded = json_decode((string) $sns['Message'], true);
                $payload = is_array($decoded) ? $decoded : [];
            }
        } else {
            $payload = $request->all();
            if ($payload === []) {
                $decoded = json_decode($request->getContent(), true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }

            if (isset($payload['Type']) && $payload['Type'] === 'Notification' && isset($payload['Message'])) {
                $decoded = json_decode($payload['Message'], true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }
        }

        $eventType = strtolower($payload['eventType'] ?? $payload['notificationType'] ?? '');
        $messageId = $payload['mail']['messageId'] ?? null;

        if (!$messageId || !$eventType) {
            return response()->json(['status' => 'ignored']);
        }

        $recipient = CampaignRecipient::where('ses_message_id', $messageId)->first();
        if (!$recipient) {
            return response()->json(['status' => 'recipient_not_found']);
        }

        $campaign = $recipient->campaign;

        match ($eventType) {
            'delivery' => $this->handleDelivery($campaign, $recipient, $messageId),
            'bounce' => $this->handleBounce($campaign, $recipient, $messageId, $payload['bounce'] ?? [], $sendingService),
            'complaint' => $this->handleComplaint($campaign, $recipient, $messageId, $sendingService),
            'reject' => $this->handleReject($campaign, $recipient, $messageId, $payload['reject'] ?? []),
            'open' => $this->handleOpen($campaign, $recipient, $messageId, $payload['open'] ?? [], $request),
            'click' => $this->handleClick($campaign, $recipient, $messageId, $payload['click'] ?? [], $request),
            default => null,
        };

        return response()->json(['status' => 'processed']);
    }

    protected function handleDelivery(Campaign $campaign, CampaignRecipient $recipient, string $messageId): void
    {
        if (in_array($recipient->status, ['delivered', 'bounced', 'complained', 'rejected'], true)) {
            return;
        }
        $recipient->update(['status' => 'delivered', 'delivered_at' => now()]);
        $campaign->increment('delivered_count');
        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'delivery',
            'occurred_at' => now(),
        ]);
    }

    protected function handleBounce(
        Campaign $campaign,
        CampaignRecipient $recipient,
        string $messageId,
        array $bounce,
        CampaignSendingService $sendingService
    ): void {
        if ($recipient->status === 'bounced') {
            return;
        }

        $bounceType = $bounce['bounceType'] ?? 'Permanent';
        $isHard = strtolower($bounceType) === 'permanent';

        $recipient->update([
            'status' => 'bounced',
            'bounce_type' => $bounceType,
            'bounce_reason' => $bounce['bouncedRecipients'][0]['diagnosticCode'] ?? 'Bounced',
        ]);

        $campaign->increment($isHard ? 'hard_bounce_count' : 'soft_bounce_count');

        if ($isHard) {
            Suppression::updateOrCreate(
                ['email' => strtolower($recipient->email)],
                [
                    'reason' => 'hard_bounce',
                    'bounce_type' => $bounceType,
                    'source_campaign_id' => $campaign->id,
                    'event_details' => $bounce['bouncedRecipients'][0]['diagnosticCode'] ?? 'Hard bounce from SES',
                    'status' => 'active',
                    'suppressed_at' => now(),
                ]
            );
            Contact::whereRaw('LOWER(email) = ?', [strtolower(trim((string) $recipient->email))])
                ->update(['status' => 'bounced']);
        }

        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'bounce',
            'occurred_at' => now(),
        ]);

        $sendingService->checkSafetyThresholds($campaign->fresh());
    }

    protected function handleComplaint(
        Campaign $campaign,
        CampaignRecipient $recipient,
        string $messageId,
        CampaignSendingService $sendingService
    ): void {
        if ($recipient->status === 'complained') {
            return;
        }

        $recipient->update(['status' => 'complained']);
        $campaign->increment('complaint_count');

        Suppression::updateOrCreate(
            ['email' => strtolower($recipient->email)],
            [
                'reason' => 'complaint',
                'source_campaign_id' => $campaign->id,
                'event_details' => 'Spam complaint reported via SES',
                'status' => 'active',
                'suppressed_at' => now(),
            ]
        );
        Contact::whereRaw('LOWER(email) = ?', [strtolower(trim((string) $recipient->email))])
            ->update(['status' => 'complained']);

        DeliverabilityAlert::create([
            'campaign_id' => $campaign->id,
            'sender_identity_id' => $campaign->sender_identity_id,
            'severity' => 'warning',
            'type' => 'complaint_received',
            'title' => "Spam complaint on '{$campaign->name}'",
            'message' => "Recipient {$recipient->email} filed a complaint.",
        ]);

        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'complaint',
            'occurred_at' => now(),
        ]);

        $sendingService->checkSafetyThresholds($campaign->fresh());
    }

    protected function handleReject(Campaign $campaign, CampaignRecipient $recipient, string $messageId, array $reject): void
    {
        if ($recipient->status === 'rejected') {
            return;
        }

        $recipient->update([
            'status' => 'rejected',
            'bounce_reason' => $reject['reason'] ?? 'Rejected by SES',
        ]);
        $campaign->increment('reject_count');

        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'reject',
            'occurred_at' => now(),
        ]);
    }

    protected function handleOpen(Campaign $campaign, CampaignRecipient $recipient, string $messageId, array $open, Request $request): void
    {
        $timestamp = isset($open['timestamp']) ? (string) $open['timestamp'] : null;
        if ($this->isReplayedEngagement($recipient, 'open', $timestamp)) {
            return;
        }

        $occurredAt = $this->eventOccurredAt($timestamp);
        $campaign->increment('open_count');
        $recipient->increment('open_count');
        if (is_null($recipient->opened_at)) {
            $recipient->update(['opened_at' => $occurredAt]);
            $campaign->increment('unique_open_count');
        }
        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'open',
            'ip_address' => $open['ipAddress'] ?? $request->ip(),
            'user_agent' => $open['userAgent'] ?? $request->userAgent(),
            'occurred_at' => $occurredAt,
        ]);
    }

    protected function handleClick(Campaign $campaign, CampaignRecipient $recipient, string $messageId, array $click, Request $request): void
    {
        $timestamp = isset($click['timestamp']) ? (string) $click['timestamp'] : null;
        if ($this->isReplayedEngagement($recipient, 'click', $timestamp)) {
            return;
        }

        $occurredAt = $this->eventOccurredAt($timestamp);
        $campaign->increment('click_count');
        $recipient->increment('click_count');
        if (is_null($recipient->clicked_at)) {
            $recipient->update(['clicked_at' => $occurredAt]);
            $campaign->increment('unique_click_count');
        }
        CampaignEvent::create([
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id,
            'ses_message_id' => $messageId,
            'event_type' => 'click',
            'url' => $click['link'] ?? null,
            'ip_address' => $click['ipAddress'] ?? $request->ip(),
            'user_agent' => $click['userAgent'] ?? $request->userAgent(),
            'occurred_at' => $occurredAt,
        ]);
    }

    protected function isReplayedEngagement(CampaignRecipient $recipient, string $eventType, ?string $timestamp): bool
    {
        if ($timestamp === null || $timestamp === '') {
            return false;
        }

        try {
            $occurredAt = Carbon::parse($timestamp);
        } catch (\Throwable) {
            return false;
        }

        return CampaignEvent::query()
            ->where('campaign_recipient_id', $recipient->id)
            ->where('event_type', $eventType)
            ->where('occurred_at', $occurredAt)
            ->exists();
    }

    protected function eventOccurredAt(?string $timestamp): Carbon
    {
        if ($timestamp === null || $timestamp === '') {
            return now();
        }

        try {
            return Carbon::parse($timestamp);
        } catch (\Throwable) {
            return now();
        }
    }
}
