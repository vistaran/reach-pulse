<?php

namespace App\Services\Campaign;

use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignContactOverride;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactSegment;
use App\Models\DeliverabilityAlert;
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

        $campaign->loadMissing('user.role');
        $sender = $campaign->senderIdentity;
        if (!$sender || $sender->status !== 'active') {
            $errors[] = 'Selected sender identity is inactive or missing.';
        } elseif ($sender->verification_status !== 'verified') {
            $errors[] = 'Sender identity is not verified in Amazon SES.';
        } elseif (!$this->ownerCanUseSender($campaign)) {
            $errors[] = 'The campaign owner is no longer assigned to this sender identity.';
        }

        $sesAccount = $sender?->awsSesAccount;
        if (!$sesAccount || !$sesAccount->is_active || !$sesAccount->sending_enabled) {
            $errors[] = 'Associated AWS SES account is disabled.';
        }

        if ($campaign->type === 'marketing' && !str_contains($campaign->html_content, '{{unsubscribe_url}}')) {
            $warnings[] = 'Marketing campaign should include {{unsubscribe_url}}. A compliance footer will be appended automatically.';
        }

        if ($campaign->uses_ai_personalization) {
            $recipientCount = CampaignEmailDraft::query()
                ->where('campaign_id', $campaign->id)
                ->where('status', 'approved')
                ->count();
            $recipientCount += CampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', ['queued', 'pending'])
                ->count();
            if ($recipientCount === 0) {
                $errors[] = 'No approved AI drafts are waiting to send.';
            }
        } else {
            $recipientCount = $this->resolveEligibleContactsQuery($campaign)->count();
            if ($recipientCount === 0) {
                $errors[] = 'No eligible, non-suppressed recipients found for this campaign.';
            }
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
    public function resolveEligibleContactsQuery(Campaign $campaign, bool $applyExcludedContacts = true)
    {
        $campaign->loadMissing('user.role');
        if (!$campaign->user) {
            return Contact::query()->whereRaw('0 = 1');
        }

        $ownerIds = $campaign->user->accessibleOwnerIds();

        $query = Contact::query()
            ->where('status', 'active')
            ->where('consent_status', 'opted_in')
            ->whereRaw(
                'LOWER(email) NOT IN (SELECT LOWER(email) FROM suppressions WHERE status = ?)',
                ['active']
            );

        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        $groupIds = $this->accessibleGroupIds($campaign->target_group_ids ?? [], $ownerIds);
        $contactIds = array_values(array_filter(array_map('intval', $campaign->target_contact_ids ?? [])));
        $hasGroups = !empty($campaign->target_group_ids);
        $hasContacts = $contactIds !== [];

        if ($hasGroups || $hasContacts) {
            $query->where(function ($targetQuery) use ($hasGroups, $groupIds, $hasContacts, $contactIds) {
                if ($hasGroups) {
                    if ($groupIds === []) {
                        $targetQuery->whereRaw('0 = 1');
                    } else {
                        $targetQuery->whereHas('groups', function ($q) use ($groupIds) {
                            $q->whereIn('contact_groups.id', $groupIds);
                        });
                    }
                }
                if ($hasContacts) {
                    $method = $hasGroups ? 'orWhereIn' : 'whereIn';
                    $targetQuery->{$method}('id', $contactIds);
                }
            });
        }

        $this->applySegmentFilters($query, $campaign->target_segment_ids ?? [], $ownerIds);

        $excludeGroupIds = $campaign->exclude_group_ids ?? [];
        if (!empty($excludeGroupIds)) {
            $query->whereDoesntHave('groups', function ($q) use ($excludeGroupIds) {
                $q->whereIn('contact_groups.id', $excludeGroupIds);
            });
        }

        if ($applyExcludedContacts) {
            $excludedContactIds = array_values(array_filter(array_map('intval', $campaign->excluded_contact_ids ?? [])));
            if ($excludedContactIds !== []) {
                $query->whereNotIn('id', $excludedContactIds);
            }
        }

        return $query;
    }

    /**
     * Launch campaign: snapshot recipients and dispatch queued jobs.
     */
    public function launch(Campaign $campaign): void
    {
        if ($campaign->uses_ai_personalization) {
            $this->launchAiCampaign($campaign);

            return;
        }

        $shouldDispatch = false;

        DB::transaction(function () use ($campaign, &$shouldDispatch) {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            if (!$locked || in_array($locked->status, ['queued', 'sending', 'completed'], true)) {
                return;
            }

            $campaign->setRawAttributes($locked->getAttributes(), true);
            $campaign->syncOriginal();

            $contacts = $this->resolveEligibleContactsQuery($campaign)->get();
            $overrides = CampaignContactOverride::query()
                ->where('campaign_id', $campaign->id)
                ->get()
                ->keyBy('contact_id');

            $recipientsData = [];
            $now = now();
            foreach ($contacts as $contact) {
                $override = $overrides->get($contact->id);
                $recipientsData[] = [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'email' => strtolower(trim($contact->email)),
                    'subject_override' => $override?->subject ?: null,
                    'html_override' => $override?->html_content ?: null,
                    'tracking_token' => Str::random(48),
                    'status' => 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($recipientsData, 500) as $chunk) {
                CampaignRecipient::insertOrIgnore($chunk);
            }

            $queued = CampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->where('status', 'queued')
                ->count();

            if ($queued === 0) {
                $campaign->update([
                    'status' => 'failed',
                    'pause_reason' => 'No eligible recipients were available to send.',
                    'total_recipients' => CampaignRecipient::where('campaign_id', $campaign->id)->count(),
                    'started_at' => $campaign->started_at ?? $now,
                ]);
                $shouldDispatch = false;

                return;
            }

            $campaign->update([
                'status' => 'queued',
                'pause_reason' => null,
                'total_recipients' => CampaignRecipient::where('campaign_id', $campaign->id)->count(),
                'started_at' => $campaign->started_at ?? $now,
            ]);

            $shouldDispatch = true;
        });

        if (!$shouldDispatch) {
            return;
        }

        $this->dispatchQueuedRecipients($campaign);
    }

    /**
     * Resume queued recipients on a paused AI campaign, or queue leftover
     * approved drafts when the campaign has not started sending yet.
     */
    private function launchAiCampaign(Campaign $campaign): void
    {
        if ($campaign->status !== 'paused') {
            app(ApprovedDraftDispatchService::class)->queueApproved($campaign);

            return;
        }

        $shouldDispatch = false;

        DB::transaction(function () use ($campaign, &$shouldDispatch) {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'paused') {
                return;
            }

            $queued = CampaignRecipient::query()
                ->where('campaign_id', $locked->id)
                ->where('status', 'queued')
                ->count();

            if ($queued === 0) {
                return;
            }

            $locked->update([
                'status' => 'queued',
                'pause_reason' => null,
                'started_at' => $locked->started_at ?? now(),
            ]);

            $campaign->setRawAttributes($locked->fresh()->getAttributes(), true);
            $campaign->syncOriginal();
            $shouldDispatch = true;
        });

        if ($shouldDispatch) {
            $this->dispatchQueuedRecipients($campaign);
        }
    }

    private function dispatchQueuedRecipients(Campaign $campaign): void
    {
        $rate = max(1, (int) $campaign->send_rate_per_second);
        $batchSize = max(1, (int) ($campaign->batch_size ?: 50));
        $index = 0;

        CampaignRecipient::where('campaign_id', $campaign->id)
            ->where('status', 'queued')
            ->chunkById($batchSize, function ($recipients) use ($campaign, $rate, &$index) {
                foreach ($recipients as $recipient) {
                    $delaySeconds = intdiv($index, $rate);
                    SendCampaignEmailJob::dispatch($campaign->id, $recipient->id)
                        ->delay(now()->addSeconds($delaySeconds));
                    $index++;
                }
            });
    }

    /**
     * Send campaigns whose schedule is due. Invalid campaigns are marked failed
     * so the scheduler does not leave them queued with nothing to send.
     */
    public function launchDueScheduledCampaigns(): void
    {
        $dueCampaigns = Campaign::query()
            ->where('status', 'scheduled')
            ->where('scheduled_at', '<=', now())
            ->get();

        foreach ($dueCampaigns as $campaign) {
            $validation = $this->validateForLaunch($campaign);
            if (! $validation['valid']) {
                $campaign->update([
                    'status' => 'failed',
                    'pause_reason' => mb_substr(implode(' ', $validation['errors']), 0, 255),
                ]);

                continue;
            }

            $this->launch($campaign);
        }
    }

    private function ownerCanUseSender(Campaign $campaign): bool
    {
        $owner = $campaign->user;
        if (!$owner) {
            return false;
        }

        if ($owner->isSuperAdmin()) {
            return true;
        }

        return $owner->senderIdentities()
            ->where('sender_identities.id', $campaign->sender_identity_id)
            ->exists();
    }

    /**
     * @param  array<int>|null  $ownerIds
     * @param  array<int>  $groupIds
     * @return array<int>
     */
    private function accessibleGroupIds(array $groupIds, ?array $ownerIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        $query = ContactGroup::query()->whereIn('id', $groupIds);
        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * A contact must match at least one selected segment.
     *
     * @param  array<int>|null  $ownerIds
     * @param  array<int>  $segmentIds
     */
    private function applySegmentFilters($query, array $segmentIds, ?array $ownerIds): void
    {
        if ($segmentIds === []) {
            return;
        }

        $segments = ContactSegment::query()->whereIn('id', $segmentIds);
        if ($ownerIds !== null) {
            $segments->whereIn('owner_id', $ownerIds);
        }
        $segments = $segments->get();

        if ($segments->isEmpty()) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where(function ($outer) use ($segments) {
            foreach ($segments as $segment) {
                $outer->orWhere(function ($segmentQuery) use ($segment) {
                    $this->applySegmentRules(
                        $segmentQuery,
                        is_array($segment->rules) ? $segment->rules : [],
                        $segment->match_type ?? 'all'
                    );
                });
            }
        });
    }

    private function applySegmentRules($query, array $rules, string $matchType): void
    {
        $allowed = [
            'first_name', 'last_name', 'email', 'company', 'job_title',
            'phone', 'country', 'city', 'status', 'consent_status',
        ];
        $boolean = $matchType === 'any' ? 'or' : 'and';
        $applied = false;

        $query->where(function ($inner) use ($rules, $allowed, $boolean, &$applied) {
            foreach ($rules as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $field = (string) ($rule['field'] ?? '');
                $operator = (string) ($rule['operator'] ?? '=');
                $value = (string) ($rule['value'] ?? '');
                if (!in_array($field, $allowed, true)) {
                    continue;
                }

                $applied = true;
                $method = $boolean === 'or' ? 'orWhere' : 'where';
                if ($operator === '!=') {
                    $inner->{$method}($field, '!=', $value);
                } elseif ($operator === 'like') {
                    $inner->{$method}($field, 'like', '%' . $value . '%');
                } elseif ($operator === 'not_like') {
                    $inner->{$method}($field, 'not like', '%' . $value . '%');
                } else {
                    $inner->{$method}($field, '=', $value);
                }
            }

            if (!$applied) {
                $inner->whereRaw('0 = 1');
            }
        });
    }

    /**
     * Check safety thresholds and auto-pause campaign if critical thresholds are breached.
     */
    public function checkSafetyThresholds(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            if (!$locked || in_array($locked->status, ['paused', 'cancelled', 'completed', 'failed'], true)) {
                return;
            }

            $sent = max(1, (int) $locked->sent_count);
            if ($sent < 20) {
                return;
            }

            $bounceRate = ($locked->hard_bounce_count / $sent) * 100;
            $complaintRate = ($locked->complaint_count / $sent) * 100;

            $bounceCritical = (float) config('ses.safety_thresholds.bounce_critical_pct', 5.0);
            $complaintCritical = (float) config('ses.safety_thresholds.complaint_critical_pct', 0.1);

            if ($bounceRate < $bounceCritical && $complaintRate < $complaintCritical) {
                return;
            }

            $reason = $bounceRate >= $bounceCritical
                ? sprintf('Auto-paused: Hard bounce rate %.2f%% exceeded critical threshold (%.2f%%).', $bounceRate, $bounceCritical)
                : sprintf('Auto-paused: Complaint rate %.2f%% exceeded critical threshold (%.2f%%).', $complaintRate, $complaintCritical);

            $locked->update([
                'status' => 'paused',
                'pause_reason' => $reason,
            ]);

            DeliverabilityAlert::create([
                'campaign_id' => $locked->id,
                'sender_identity_id' => $locked->sender_identity_id,
                'severity' => 'critical',
                'type' => $bounceRate >= $bounceCritical ? 'high_bounce_rate' : 'high_complaint_rate',
                'title' => "Campaign '{$locked->name}' auto-paused",
                'message' => $reason,
            ]);
        });
    }
}
