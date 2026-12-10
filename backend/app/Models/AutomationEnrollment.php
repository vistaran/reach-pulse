<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationEnrollment extends Model
{
    protected $fillable = [
        'automation_id',
        'contact_id',
        'current_step_id',
        'status',
        'next_run_at',
    ];

    protected function casts(): array
    {
        return [
            'next_run_at' => 'datetime',
        ];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
