<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SenderIdentity extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'aws_ses_account_id',
        'sending_domain_id',
        'display_name',
        'email',
        'reply_to_email',
        'ses_identity_arn',
        'verification_status',
        'dkim_status',
        'status',
        'is_default',
        'daily_limit',
        'daily_sent',
        'daily_sent_reset_date',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'daily_sent_reset_date' => 'date',
        ];
    }

    public function awsSesAccount(): BelongsTo
    {
        return $this->belongsTo(AwsSesAccount::class);
    }

    public function sendingDomain(): BelongsTo
    {
        return $this->belongsTo(SendingDomain::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_sender_assignments')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    /**
     * Zero daily send counts whose reset date is missing or before today.
     * A second run on the same day leaves counters that were already reset.
     */
    public static function resetStaleDailyCounters(): int
    {
        $today = now()->toDateString();

        return static::query()
            ->where(function ($query) use ($today) {
                $query->whereNull('daily_sent_reset_date')
                    ->orWhere('daily_sent_reset_date', '<', $today);
            })
            ->update([
                'daily_sent' => 0,
                'daily_sent_reset_date' => $today,
            ]);
    }
}
