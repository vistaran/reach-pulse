<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AwsSesAccount;
use App\Services\Ses\SesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SesSettingsController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => AwsSesAccount::all(),
            'mock_mode' => (bool) config('ses.mock_mode', true),
        ]);
    }

    public function update(Request $request, AwsSesAccount $awsSesAccount): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'region' => ['sometimes', 'string', 'max:50'],
            'access_key_id' => ['nullable', 'string'],
            'secret_access_key' => ['nullable', 'string'],
            'configuration_set' => ['nullable', 'string', 'max:255'],
            'sending_enabled' => ['boolean'],
        ]);

        if (empty($validated['access_key_id'])) {
            unset($validated['access_key_id']);
        }
        if (empty($validated['secret_access_key'])) {
            unset($validated['secret_access_key']);
        }

        $awsSesAccount->update($validated);

        return response()->json(['data' => $awsSesAccount->fresh()]);
    }

    public function syncQuota(AwsSesAccount $awsSesAccount, SesService $sesService): JsonResponse
    {
        $details = $sesService->getAccountDetails($awsSesAccount);
        if ($details['success']) {
            $awsSesAccount->update([
                'production_access' => $details['production_access'],
                'sending_enabled' => $details['sending_enabled'],
                'daily_quota' => $details['daily_quota'],
                'max_send_rate' => $details['max_send_rate'],
                'sent_last_24_hours' => $details['sent_last_24_hours'],
                'last_synced_at' => now(),
            ]);
        }

        return response()->json([
            'data' => $awsSesAccount->fresh(),
            'ses_details' => $details,
        ]);
    }
}
