<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\Campaign\CampaignSendingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CampaignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Campaign::with(['senderIdentity:id,display_name,email', 'user:id,name']);

        if ($user->isEmployee()) {
            $query->where('user_id', $user->id);
        } elseif ($user->isManager()) {
            $subIds = $user->subordinates()->pluck('id')->push($user->id);
            $query->whereIn('user_id', $subIds);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json($query->latest()->paginate(20));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['in:marketing,outreach,transactional'],
            'sender_identity_id' => ['required', 'exists:sender_identities,id'],
            'email_template_id' => ['nullable', 'exists:email_templates,id'],
            'subject' => ['required', 'string', 'max:255'],
            'preview_text' => ['nullable', 'string', 'max:255'],
            'reply_to_email' => ['nullable', 'email'],
            'html_content' => ['required', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'target_group_ids' => ['array'],
            'exclude_group_ids' => ['array'],
            'batch_size' => ['integer', 'min:10', 'max:500'],
            'send_rate_per_second' => ['integer', 'min:1', 'max:50'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $campaign = Campaign::create([
            ...$validated,
            'user_id' => $request->user()->id,
            'status' => !empty($validated['scheduled_at']) ? 'scheduled' : 'draft',
        ]);

        return response()->json(['data' => $campaign->load('senderIdentity')], 201);
    }

    public function show(Campaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $campaign->load(['senderIdentity:id,display_name,email', 'user:id,name']),
        ]);
    }

    public function validateLaunch(Campaign $campaign, CampaignSendingService $service): JsonResponse
    {
        return response()->json($service->validateForLaunch($campaign));
    }

    public function launch(Campaign $campaign, CampaignSendingService $service): JsonResponse
    {
        $validation = $service->validateForLaunch($campaign);
        if (!$validation['valid']) {
            return response()->json([
                'message' => 'Campaign failed pre-send validation.',
                'errors' => $validation['errors'],
            ], 422);
        }

        $service->launch($campaign);

        return response()->json([
            'message' => 'Campaign queued for sending.',
            'data' => $campaign->fresh(),
        ]);
    }

    public function pause(Campaign $campaign): JsonResponse
    {
        $campaign->update(['status' => 'paused', 'pause_reason' => 'Paused by user']);
        return response()->json(['data' => $campaign->fresh()]);
    }

    public function cancel(Campaign $campaign): JsonResponse
    {
        $campaign->update(['status' => 'cancelled']);
        return response()->json(['data' => $campaign->fresh()]);
    }

    public function analytics(Campaign $campaign): JsonResponse
    {
        $sent = max(1, $campaign->sent_count);
        $delivered = max(1, $campaign->delivered_count ?: $campaign->sent_count);

        return response()->json([
            'campaign' => $campaign,
            'rates' => [
                'delivery_rate' => round(($campaign->delivered_count / $sent) * 100, 2),
                'bounce_rate' => round((($campaign->hard_bounce_count + $campaign->soft_bounce_count) / $sent) * 100, 2),
                'complaint_rate' => round(($campaign->complaint_count / $sent) * 100, 3),
                'open_rate' => round(($campaign->unique_open_count / $delivered) * 100, 2),
                'click_rate' => round(($campaign->unique_click_count / $delivered) * 100, 2),
            ],
            'recipients' => $campaign->recipients()->latest()->paginate(50),
        ]);
    }
}
