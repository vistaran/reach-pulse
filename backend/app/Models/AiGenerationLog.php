<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGenerationLog extends Model
{
    protected $fillable = [
        'generation_job_id',
        'campaign_id',
        'contact_id',
        'provider',
        'model',
        'operation',
        'prompt_version',
        'input_tokens',
        'output_tokens',
        'cost',
        'status',
        'error_message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'cost' => 'float',
            'metadata' => 'array',
        ];
    }

    public function generationJob(): BelongsTo
    {
        return $this->belongsTo(AiGenerationJob::class, 'generation_job_id');
    }
}
