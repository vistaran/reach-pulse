<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds === null) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($ownerIds) {
            $inner->whereNull('campaign_id')
                ->orWhereHas('campaign', fn (Builder $campaign) => $campaign->whereIn('user_id', $ownerIds));
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->isSuperAdmin() || $this->campaign_id === null) {
            return true;
        }

        $this->loadMissing('campaign');

        return $this->campaign !== null && $user->canManageRecord((int) $this->campaign->user_id);
    }
}
