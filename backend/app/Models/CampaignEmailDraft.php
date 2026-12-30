<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CampaignEmailDraft extends Model
{
    protected $fillable = [
        'campaign_id',
        'contact_id',
        'company_research_id',
        'generation_job_id',
        'research_key',
        'subject',
        'email_body',
        'personalisation_summary',
        'facts_used',
        'source_urls',
        'quality_review',
        'quality_score',
        'versions',
        'regeneration_feedback',
        'provider',
        'model',
        'prompt_version',
        'confidence',
        'status',
        'error_message',
        'human_edited',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'facts_used' => 'array',
            'source_urls' => 'array',
            'quality_review' => 'array',
            'versions' => 'array',
            'human_edited' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function companyResearch(): BelongsTo
    {
        return $this->belongsTo(CompanyResearch::class);
    }

    public function generationJob(): BelongsTo
    {
        return $this->belongsTo(AiGenerationJob::class, 'generation_job_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function recipient(): HasOne
    {
        return $this->hasOne(CampaignRecipient::class, 'ai_draft_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CampaignAttachment::class, 'campaign_email_draft_id');
    }
}
