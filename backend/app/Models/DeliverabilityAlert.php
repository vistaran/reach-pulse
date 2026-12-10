<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliverabilityAlert extends Model
{
    protected $fillable = [
        'campaign_id',
        'sender_identity_id',
        'sending_domain_id',
        'severity',
        'type',
        'title',
        'message',
        'is_resolved',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'is_resolved' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }
}
