<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainHealthCheck extends Model
{
    protected $fillable = [
        'sending_domain_id',
        'spf_result',
        'dkim_result',
        'dmarc_result',
        'mx_result',
        'blacklist_result',
        'score',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'spf_result' => 'array',
            'dkim_result' => 'array',
            'dmarc_result' => 'array',
            'mx_result' => 'array',
            'blacklist_result' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function sendingDomain(): BelongsTo
    {
        return $this->belongsTo(SendingDomain::class);
    }
}
