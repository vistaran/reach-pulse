<?php

use App\Models\SenderIdentity;
use App\Services\Campaign\CampaignSendingService;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    app(CampaignSendingService::class)->launchDueScheduledCampaigns();
})->everyMinute();

Schedule::call(function () {
    SenderIdentity::resetStaleDailyCounters();
})->daily();
