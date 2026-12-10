<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Suppression extends Model
{
    protected $fillable = [
        'email',
        'reason',
        'bounce_type',
        'source_campaign_id',
        'event_details',
        'added_by',
        'status',
        'suppressed_at',
    ];

    protected function casts(): array
    {
        return [
            'suppressed_at' => 'datetime',
        ];
    }

    public function sourceCampaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'source_campaign_id');
    }

    public function addedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public static function isSuppressed(string $email): bool
    {
        return static::where('email', strtolower(trim($email)))
            ->where('status', 'active')
            ->exists();
    }
}
