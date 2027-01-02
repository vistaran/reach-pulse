<?php

namespace App\Services\Campaign;

use App\Jobs\SendCampaignEmailJob;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Suppression;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovedDraftDispatchService
{
    public function queueApproved(Campaign $campaign): int
    {
        $queued = 0;
        CampaignEmailDraft::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'approved')
            ->orderBy('id')
            ->chunkById(100, function ($drafts) use (&$queued) {
                foreach ($drafts as $draft) {
                    $draft->loadMissing('campaign.user');
                    $this->queue($draft, $draft->campaign->user);
                    $queued++;
                }
            });

        return $queued;
    }

    public function queue(CampaignEmailDraft $draft, User $user): CampaignEmailDraft
    {
        $draft->loadMissing(['campaign.senderIdentity.awsSesAccount', 'contact']);
        $campaign = $draft->campaign;
        $contact = $draft->contact;

        if (!$campaign || !$contact) {
            throw ValidationException::withMessages(['draft' => ['This draft is missing its campaign or contact.']]);
        }

        if (!$user->canManageRecord((int) $campaign->user_id)) {
            abort(403, 'Forbidden. You do not have access to this campaign.');
        }

        if (in_array($campaign->status, ['cancelled', 'failed', 'paused', 'completed'], true)) {
            throw ValidationException::withMessages(['campaign' => ['This campaign is not accepting sends.']]);
        }

        $this->assertSendable($draft, $contact);

        $recipientId = null;
        DB::transaction(function () use ($draft, $campaign, $contact, $user, &$recipientId) {
            $locked = CampaignEmailDraft::query()->whereKey($draft->id)->lockForUpdate()->first();
            if (!$locked || in_array($locked->status, ['queued', 'sent', 'skipped', 'rejected'], true)) {
                throw ValidationException::withMessages(['draft' => ['This draft cannot be sent from its current status.']]);
            }

            $recipient = CampaignRecipient::query()->firstOrCreate(
                ['campaign_id' => $campaign->id, 'contact_id' => $contact->id],
                [
                    'email' => strtolower(trim($contact->email)),
                    'status' => 'pending',
                ]
            );

            if (!$recipient->wasRecentlyCreated && in_array($recipient->status, ['pending', 'queued', 'sent', 'delivered', 'complained', 'bounced'], true)) {
                throw ValidationException::withMessages(['draft' => ['This contact already has a send in progress or completed for this campaign.']]);
            }

            $created = $recipient->wasRecentlyCreated;
            $recipient->update([
                'email' => strtolower(trim($contact->email)),
                'subject_override' => $locked->subject,
                'html_override' => $locked->email_body,
                'ai_draft_id' => $locked->id,
                'status' => 'queued',
            ]);

            $locked->update([
                'status' => 'queued',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            if (in_array($campaign->status, ['draft', 'scheduled', 'pending_approval'], true)) {
                $campaign->update([
                    'status' => 'queued',
                    'started_at' => $campaign->started_at ?? now(),
                ]);
            }
            if ($created) {
                $campaign->increment('total_recipients');
            }

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'ai_draft_approved',
                'entity_type' => 'campaign_email_draft',
                'entity_id' => $locked->id,
                'new_values' => [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'recipient_id' => $recipient->id,
                ],
                'ip_address' => request()?->ip(),
            ]);

            $recipientId = $recipient->id;
            $draft->setRawAttributes($locked->fresh()->getAttributes(), true);
        });

        if ($recipientId) {
            SendCampaignEmailJob::dispatch($campaign->id, $recipientId);
        }

        return $draft->fresh();
    }

    /**
     * @return array{queued: int, skipped: int}
     */
    public function bulkApprove(Campaign $campaign, User $user): array
    {
        $queued = 0;
        $skipped = 0;

        CampaignEmailDraft::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'ready')
            ->orderBy('id')
            ->chunkById(100, function ($drafts) use ($user, &$queued, &$skipped) {
                foreach ($drafts as $draft) {
                    if (($draft->quality_review['status'] ?? null) !== 'approved') {
                        $skipped++;
                        continue;
                    }
                    try {
                        $this->queue($draft, $user);
                        $queued++;
                    } catch (ValidationException) {
                        $skipped++;
                    }
                }
            });

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    private function assertSendable(CampaignEmailDraft $draft, Contact $contact): void
    {
        $editable = in_array($draft->status, ['ready', 'needs_revision', 'approved'], true);
        $manual = $draft->human_edited && trim((string) $draft->subject) !== '' && trim((string) $draft->email_body) !== '';
        if (!$editable && !$manual) {
            throw ValidationException::withMessages([
                'draft' => ['Approve a reviewed draft, or edit the subject and body before approving.'],
            ]);
        }

        if (trim((string) $draft->subject) === '' || trim((string) $draft->email_body) === '') {
            throw ValidationException::withMessages(['draft' => ['The draft needs a subject and body before it can be approved.']]);
        }

        if ($contact->status !== 'active' || $contact->consent_status !== 'opted_in') {
            throw ValidationException::withMessages(['contact' => ['This contact is not eligible to receive email.']]);
        }

        if (Suppression::isSuppressed($contact->email)) {
            throw ValidationException::withMessages(['contact' => ['This contact is on the suppression list.']]);
        }

        $sender = $draft->campaign?->senderIdentity;
        if (!$sender || $sender->status !== 'active' || $sender->verification_status !== 'verified') {
            throw ValidationException::withMessages(['sender' => ['The campaign sender identity is not verified.']]);
        }

        $account = $sender->awsSesAccount;
        if (!$account || !$account->is_active || !$account->sending_enabled) {
            throw ValidationException::withMessages(['sender' => ['The Amazon SES account for this sender is disabled.']]);
        }
    }
}
