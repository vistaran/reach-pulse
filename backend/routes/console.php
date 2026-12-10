<?php

use App\Models\Campaign;
use App\Services\Campaign\CampaignSendingService;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    $dueCampaigns = Campaign::where('status', 'scheduled')
        ->where('scheduled_at', '<=', now())
        ->get();

    $service = app(CampaignSendingService::class);
    foreach ($dueCampaigns as $campaign) {
        $service->launch($campaign);
    }
})->everyMinute();
