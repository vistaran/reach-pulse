<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ContactGroupController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DeliverabilityController;
use App\Http\Controllers\Api\EmailTemplateController;
use App\Http\Controllers\Api\PublicTrackingController;
use App\Http\Controllers\Api\SenderIdentityController;
use App\Http\Controllers\Api\SesSettingsController;
use App\Http\Controllers\Api\SesWebhookController;
use App\Http\Controllers\Api\SuppressionController;
use Illuminate\Support\Facades\Route;

// Public Auth, Webhook & Tracking Routes
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/webhooks/ses', [SesWebhookController::class, 'handle']);
Route::get('/public/track/open/{token}', [PublicTrackingController::class, 'trackOpen']);
Route::match(['get', 'post'], '/public/unsubscribe/{token}', [PublicTrackingController::class, 'unsubscribe']);

// Protected API Routes
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Sender Identities
    Route::get('/senders', [SenderIdentityController::class, 'index']);
    Route::post('/senders', [SenderIdentityController::class, 'store'])->middleware('role:super_admin,manager');
    Route::post('/senders/{senderIdentity}/verify', [SenderIdentityController::class, 'verify']);
    Route::delete('/senders/{senderIdentity}', [SenderIdentityController::class, 'destroy'])->middleware('role:super_admin');

    // Contacts & Groups
    Route::get('/contacts', [ContactController::class, 'index']);
    Route::post('/contacts', [ContactController::class, 'store']);
    Route::post('/contacts/import-csv', [ContactController::class, 'importCsv']);
    Route::delete('/contacts/{contact}', [ContactController::class, 'destroy']);

    Route::get('/groups', [ContactGroupController::class, 'index']);
    Route::post('/groups', [ContactGroupController::class, 'store']);
    Route::get('/groups/{contactGroup}/contacts', [ContactGroupController::class, 'contacts']);
    Route::post('/groups/{contactGroup}/contacts', [ContactGroupController::class, 'addContacts']);
    Route::delete('/groups/{contactGroup}/contacts/{contact}', [ContactGroupController::class, 'removeContact']);
    Route::delete('/groups/{contactGroup}', [ContactGroupController::class, 'destroy']);

    // Email Templates
    Route::get('/templates', [EmailTemplateController::class, 'index']);
    Route::post('/templates', [EmailTemplateController::class, 'store']);
    Route::put('/templates/{emailTemplate}', [EmailTemplateController::class, 'update']);
    Route::post('/templates/{emailTemplate}/duplicate', [EmailTemplateController::class, 'duplicate']);
    Route::delete('/templates/{emailTemplate}', [EmailTemplateController::class, 'destroy']);

    // Campaigns
    Route::get('/campaigns', [CampaignController::class, 'index']);
    Route::post('/campaigns', [CampaignController::class, 'store']);
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
    Route::post('/campaigns/{campaign}/validate', [CampaignController::class, 'validateLaunch']);
    Route::post('/campaigns/{campaign}/launch', [CampaignController::class, 'launch']);
    Route::post('/campaigns/{campaign}/pause', [CampaignController::class, 'pause']);
    Route::post('/campaigns/{campaign}/cancel', [CampaignController::class, 'cancel']);
    Route::get('/campaigns/{campaign}/analytics', [CampaignController::class, 'analytics']);

    // Suppressions
    Route::get('/suppressions', [SuppressionController::class, 'index']);
    Route::post('/suppressions', [SuppressionController::class, 'store']);
    Route::delete('/suppressions/{suppression}', [SuppressionController::class, 'destroy'])->middleware('role:super_admin');

    // Deliverability
    Route::get('/deliverability/domains', [DeliverabilityController::class, 'domains']);
    Route::post('/deliverability/domains/{sendingDomain}/check', [DeliverabilityController::class, 'checkDomain']);
    Route::post('/deliverability/alerts/{alert}/resolve', [DeliverabilityController::class, 'resolveAlert']);

    // Super Admin SES Settings
    Route::middleware('role:super_admin')->group(function () {
        Route::get('/settings/ses', [SesSettingsController::class, 'index']);
        Route::put('/settings/ses/{awsSesAccount}', [SesSettingsController::class, 'update']);
        Route::post('/settings/ses/{awsSesAccount}/sync', [SesSettingsController::class, 'syncQuota']);
    });
});
