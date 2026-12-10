<?php

namespace App\Services\Campaign;

use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliverabilityAlert;
use App\Models\Suppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CampaignSendingService
{
    /**
     * Validate campaign before launching.
     */
    public function validateForLaunch(Campaign $campaign): array
    {
        $errors = [];
        $warnings = [];

        $sender = $campaign->senderIdentity;
        if (!$sender || $sender->status !== 'active') {
            $errors[] = 'Selected sender identity is inactive or missing.';
        } elseif ($sender->verification_status !== 'verified') {
            $errors[] = 'Sender identity is not verified in Amazon SES.';
        }

        $sesAccount = $sender?->awsSesAccount;
        if (!$sesAccount || !$sesAccount->is_active || !$sesAccount->sending_enabled) {
            $errors[] = 'Associated AWS SES account is disabled.';
        }

        if ($campaign->type === 'marketing' && !str_contains($campaign->html_content, '{{unsubscribe_url}}')) {
            $warnings[] = 'Marketing campaign should include {{unsubscribe_url}}. A compliance footer will be appended automatically.';
        }

        $recipientCount = $this->resolveEligibleContactsQuery($campaign)->count();
        if ($recipientCount === 0) {
            $errors[] = 'No eligible, non-suppressed recipients found for this campaign.';
        }

        if ($sesAccount && ($sesAccount->sent_last_24_hours + $recipientCount) > $sesAccount->daily_quota) {
            $warnings[] = "Estimated recipients ({$recipientCount}) may exceed remaining AWS SES 24h quota ({$sesAccount->daily_quota}).";
        }

        return [
            'valid' => count($errors) === 0,
            'errors' => $errors,
            'warnings' => $warnings,
            'eligible_recipients' => $recipientCount,
        ];
    }

    /**
     * Resolve eligible contacts excluding suppressed, unsubscribed, bounced, or complained contacts.
     */
    public function resolveEligibleContactsQuery(Campaign $campaign)
    {
        $query = Contact::query()
            ->where('status', 'active')
            ->where('consent_status', 'opted_in')
            ->whereNotIn('email', function ($sub) {
                $sub->select('email')->from('suppressions')->where('status', 'active');
            });

        $groupIds = $campaign->target_group_ids ?? [];
        if (!empty($groupIds)) {
            $query->whereHas('groups', function ($q) use ($groupIds) {
                $q->whereIn('contact_groups.id', $groupIds);
            });
        }

        $excludeGroupIds = $campaign->exclude_group_ids ?? [];
        if (!empty($excludeGroupIds)) {
            $query->whereDoesntHave('groups', function ($q) use ($excludeGroupIds) {
                $q->whereIn('contact_groups.id', $excludeGroupIds);
            });
        }

        return $query;
    }

    /**
     * Launch campaign: snapshot recipients and dispatch queued jobs.
     */
    public function launch(Campaign $campaign): void
    {
        if (in_array($campaign->status, ['queued', 'sending', 'completed'], true)) {
            return; // Idempotency guard
        }

        DB::transaction(function () use ($campaign) {
            $contacts = $this->resolveEligibleContactsQuery($campaign)->get();

            $recipientsData = [];
            $now = now();
            foreach ($contacts as $contact) {
                $recipientsData[] = [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'email' => strtolower(trim($contact->email)),
                    'tracking_token' => Str::random(48),
                    'status' => 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($recipientsData, 500) as $chunk) {
                CampaignRecipient::insertOrIgnore($chunk);
            }

            $campaign->update([
                'status' => 'queued',
                'total_recipients' => count($recipientsData),
                'started_at' => $now,
            ]);
        });

        // Dispatch jobs in chunks
        CampaignRecipient::where('campaign_id', $campaign->id)
            ->where('status', 'queued')
            ->chunkById(100, function ($recipients) use ($campaign) {
                foreach ($recipients as $recipient) {
                    SendCampaignEmailJob::dispatch($campaign->id, $recipient->id);
                }
            });
    }

    /**
     * Check safety thresholds and auto-pause campaign if critical thresholds are breached.
     */
    public function checkSafetyThresholds(Campaign $campaign): void
    {
        $sent = max(1, $campaign->sent_count);
        if ($sent < 20) {
            return; // Avoid false positives on very small sample sizes
        }

        $bounceRate = ($campaign->hard_bounce_count / $sent) * 100;
        $complaintRate = ($campaign->complaint_count / $sent) * 100;

        $bounceCritical = config('ses.safety_thresholds.bounce_critical_pct', 5.0);
        $complaintCritical = config('ses.safety_thresholds.complaint_critical_pct', 0.1);

        if ($bounceRate >= $bounceCritical || $complaintRate >= $complaintCritical) {
            $reason = $bounceRate >= $bounceCritical
                ? sprintf('Auto-paused: Hard bounce rate %.2f%% exceeded critical threshold (%.2f%%).', $bounceRate, $bounceCritical)
                : sprintf('Auto-paused: Complaint rate %.2f%% exceeded critical threshold (%.2f%%).', $complaintRate, $complaintCritical);

            $campaign->update([
                'status' => 'paused',
                'pause_reason' => $reason,
            ]);

            DeliverabilityAlert::create([
                'campaign_id' => $campaign->id,
                'sender_identity_id' => $campaign->sender_identity_id,
                'severity' => 'critical',
                'type' => $bounceRate >= $bounceCritical ? 'high_bounce_rate' : 'high_complaint_rate',
                'title' => "Campaign '{$campaign->name}' auto-paused",
                'message' => $reason,
            ]);
        }
    }
}
