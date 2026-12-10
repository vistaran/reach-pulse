<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactSegment extends Model
{
    protected $fillable = ['owner_id', 'name', 'description', 'rules', 'match_type'];

    protected function casts(): array
    {
        return [
            'rules' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
