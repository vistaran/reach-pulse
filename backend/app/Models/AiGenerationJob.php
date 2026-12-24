<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiGenerationJob extends Model
{
    protected $fillable = [
        'campaign_id',
        'created_by',
        'status',
        'total_contacts',
        'total_researched',
        'total_generated',
        'total_reviewed',
        'total_approved',
        'total_failed',
        'settings',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(CampaignEmailDraft::class, 'generation_job_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AiGenerationLog::class, 'generation_job_id');
    }
}
