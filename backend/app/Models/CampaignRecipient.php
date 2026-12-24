<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CampaignRecipient extends Model
{
    protected $fillable = [
        'campaign_id',
        'contact_id',
        'email',
        'subject_override',
        'html_override',
        'ai_draft_id',
        'ses_message_id',
        'tracking_token',
        'status',
        'bounce_type',
        'bounce_reason',
        'sent_at',
        'delivered_at',
        'opened_at',
        'clicked_at',
        'unsubscribed_at',
        'open_count',
        'click_count',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CampaignRecipient $recipient) {
            if (empty($recipient->tracking_token)) {
                $recipient->tracking_token = Str::random(48);
            }
        });
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function aiDraft(): BelongsTo
    {
        return $this->belongsTo(CampaignEmailDraft::class, 'ai_draft_id');
    }
}
