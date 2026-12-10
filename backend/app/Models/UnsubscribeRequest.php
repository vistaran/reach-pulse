<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnsubscribeRequest extends Model
{
    protected $fillable = [
        'contact_id',
        'campaign_id',
        'email',
        'method',
        'ip_address',
        'user_agent',
        'reason',
    ];
}
