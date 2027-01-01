<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Campaign extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'user_id',
        'sender_identity_id',
        'email_template_id',
        'name',
        'description',
        'type',
        'subject',
        'preview_text',
        'reply_to_email',
        'cc_emails',
        'html_content',
        'plain_text_content',
        'target_group_ids',
        'target_contact_ids',
        'target_segment_ids',
        'exclude_group_ids',
        'excluded_contact_ids',
        'status',
        'pause_reason',
        'batch_size',
        'send_rate_per_second',
        'scheduled_at',
        'started_at',
        'completed_at',
        'total_recipients',
        'attempted_count',
        'sent_count',
        'delivered_count',
        'hard_bounce_count',
        'soft_bounce_count',
        'complaint_count',
        'reject_count',
        'delay_count',
        'open_count',
        'unique_open_count',
        'click_count',
        'unique_click_count',
        'unsubscribe_count',
        'idempotency_key',
        'uses_ai_personalization',
    ];

    protected function casts(): array
    {
        return [
            'target_group_ids' => 'array',
            'target_contact_ids' => 'array',
            'target_segment_ids' => 'array',
            'exclude_group_ids' => 'array',
            'excluded_contact_ids' => 'array',
            'cc_emails' => 'array',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'uses_ai_personalization' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Campaign $campaign) {
            if (empty($campaign->uuid)) {
                $campaign->uuid = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function senderIdentity(): BelongsTo
    {
        return $this->belongsTo(SenderIdentity::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'email_template_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CampaignEvent::class);
    }

    public function aiGenerationJobs(): HasMany
    {
        return $this->hasMany(AiGenerationJob::class);
    }

    public function emailDrafts(): HasMany
    {
        return $this->hasMany(CampaignEmailDraft::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CampaignAttachment::class)
            ->whereNull('campaign_email_draft_id')
            ->whereNull('contact_id');
    }

    public function contactOverrides(): HasMany
    {
        return $this->hasMany(CampaignContactOverride::class);
    }
}
