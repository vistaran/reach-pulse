<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Campaign;
use Illuminate\Http\Request;

trait AuthorizesCampaignAccess
{
    protected function authorizeCampaign(Request $request, Campaign $campaign): void
    {
        if (!$request->user()->canManageRecord((int) $campaign->user_id)) {
            abort(403, 'Forbidden. You do not have access to this campaign.');
        }
    }
}
