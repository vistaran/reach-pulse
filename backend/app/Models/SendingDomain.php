<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SendingDomain extends Model
{
    protected $fillable = [
        'aws_ses_account_id',
        'domain',
        'verification_status',
        'dkim_status',
        'dkim_tokens',
        'mail_from_domain',
        'spf_status',
        'dmarc_status',
        'health_score',
        'last_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'dkim_tokens' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }

    public function awsSesAccount(): BelongsTo
    {
        return $this->belongsTo(AwsSesAccount::class);
    }

    public function senderIdentities(): HasMany
    {
        return $this->hasMany(SenderIdentity::class);
    }

    public function healthChecks(): HasMany
    {
        return $this->hasMany(DomainHealthCheck::class);
    }
}
