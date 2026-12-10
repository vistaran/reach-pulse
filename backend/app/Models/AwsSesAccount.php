<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AwsSesAccount extends Model
{
    protected $fillable = [
        'name',
        'region',
        'access_key_id',
        'secret_access_key',
        'configuration_set',
        'is_default',
        'is_active',
        'production_access',
        'sending_enabled',
        'daily_quota',
        'max_send_rate',
        'sent_last_24_hours',
        'last_synced_at',
    ];

    protected $hidden = [
        'access_key_id',
        'secret_access_key',
    ];

    protected function casts(): array
    {
        return [
            'access_key_id' => 'encrypted',
            'secret_access_key' => 'encrypted',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'production_access' => 'boolean',
            'sending_enabled' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function sendingDomains(): HasMany
    {
        return $this->hasMany(SendingDomain::class);
    }

    public function senderIdentities(): HasMany
    {
        return $this->hasMany(SenderIdentity::class);
    }
}
