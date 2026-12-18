<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompanyResearch extends Model
{
    protected $table = 'company_research';

    protected $fillable = [
        'company_name',
        'normalized_domain',
        'website',
        'industry',
        'research_data',
        'source_urls',
        'confidence',
        'research_status',
        'error_message',
        'researched_at',
    ];

    protected function casts(): array
    {
        return [
            'research_data' => 'array',
            'source_urls' => 'array',
            'researched_at' => 'datetime',
        ];
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(CampaignEmailDraft::class);
    }
}
