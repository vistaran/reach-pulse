<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignEmailDraft;
use App\Models\ContactGroup;
use App\Models\ContactSegment;
use App\Models\EmailTemplate;
use App\Models\User;
use App\Services\Campaign\CampaignSendingService;
use App\Services\Campaign\TrackingSummary;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Campaign::with([
            'senderIdentity:id,display_name,email',
            'user:id,name',
            'attachments:id,campaign_id,original_name,mime_type,size_bytes',
        ]);
        $this->scopeOwners($query, $user, 'user_id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $totals = (clone $query)
            ->setEagerLoads([])
            ->reorder()
            ->selectRaw('
                COUNT(*) as campaigns,
                COALESCE(SUM(total_recipients), 0) as recipients,
                COALESCE(SUM(sent_count), 0) as sent,
                COALESCE(SUM(delivered_count), 0) as delivered,
                COALESCE(SUM(hard_bounce_count + soft_bounce_count), 0) as bounced,
                COALESCE(SUM(complaint_count), 0) as complaints,
                COALESCE(SUM(unique_open_count), 0) as unique_opens,
                COALESCE(SUM(open_count), 0) as opens,
                COALESCE(SUM(unique_click_count), 0) as unique_clicks,
                COALESCE(SUM(click_count), 0) as clicks,
                COALESCE(SUM(unsubscribe_count), 0) as unsubscribes
            ')
            ->first();

        $page = $query
            ->withCount([
                'recipients as failed_recipients_count' => fn ($q) => $q->where('status', 'failed'),
            ])
            ->latest()
            ->paginate(20);

        return response()->json([
            ...$page->toArray(),
            'summary' => TrackingSummary::from($totals),
        ]);
    }

    public function store(Request $request, HtmlSanitizer $sanitizer): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['in:marketing,outreach,transactional'],
            'sender_identity_id' => ['required', Rule::exists('sender_identities', 'id')->whereNull('deleted_at')],
            'email_template_id' => ['nullable', Rule::exists('email_templates', 'id')->whereNull('deleted_at')],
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
            'target_segment_ids' => ['array'],
        ]);

        $user = $request->user();
        $this->assertSenderAllowed($user, (int) $validated['sender_identity_id']);
        $this->assertTemplateAccessible($user, $validated['email_template_id'] ?? null);
        $this->assertOwnedIds($user, ContactGroup::class, $validated['target_group_ids'] ?? [], 'target_group_ids');
        $this->assertOwnedIds($user, ContactGroup::class, $validated['exclude_group_ids'] ?? [], 'exclude_group_ids');
        $this->assertOwnedIds($user, ContactSegment::class, $validated['target_segment_ids'] ?? [], 'target_segment_ids');

        $html = $sanitizer->sanitizeEmailTemplate($validated['html_content']);
        if ($html === '') {
            return response()->json(['message' => 'The campaign HTML is empty after safety checks.'], 422);
        }

        $campaign = Campaign::create([
            ...$validated,
            'html_content' => $html,
            'user_id' => $request->user()->id,
            'status' => !empty($validated['scheduled_at']) ? 'scheduled' : 'draft',
        ]);

        return response()->json(['data' => $campaign->load('senderIdentity')], 201);
    }

    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        return response()->json([
            'data' => $campaign->load(['senderIdentity:id,display_name,email', 'user:id,name']),
        ]);
    }

    public function validateLaunch(Request $request, Campaign $campaign, CampaignSendingService $service): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        return response()->json($service->validateForLaunch($campaign));
    }

    public function launch(Request $request, Campaign $campaign, CampaignSendingService $service): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (!in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true)) {
            return response()->json([
                'message' => 'Only draft, scheduled, paused, or failed campaigns can be launched.',
            ], 422);
        }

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

    public function pause(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (!in_array($campaign->status, ['queued', 'sending'], true)) {
            return response()->json([
                'message' => 'Only queued or sending campaigns can be paused.',
            ], 422);
        }

        $campaign->update(['status' => 'paused', 'pause_reason' => 'Paused by user']);
        return response()->json(['data' => $campaign->fresh()]);
    }

    public function cancel(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (in_array($campaign->status, ['completed', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Completed or cancelled campaigns cannot be cancelled again.',
            ], 422);
        }

        $campaign->update(['status' => 'cancelled']);
        $campaign->aiGenerationJobs()
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'cancelled',
                'completed_at' => now(),
            ]);

        return response()->json(['data' => $campaign->fresh()]);
    }

    public function retryFailed(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (!in_array($campaign->status, ['completed', 'failed'], true)) {
            return response()->json([
                'message' => 'Failed recipients can only be retried after a campaign has completed or failed.',
            ], 422);
        }

        $failedRecipients = $campaign->recipients()
            ->where('status', 'failed')
            ->orderBy('id')
            ->get();

        if ($failedRecipients->isEmpty()) {
            return response()->json([
                'message' => 'There are no failed recipients to retry.',
            ], 422);
        }

        $recipientIds = [];
        DB::transaction(function () use ($campaign, $failedRecipients, &$recipientIds) {
            $campaign->update([
                'status' => 'queued',
                'completed_at' => null,
                'pause_reason' => null,
            ]);

            foreach ($failedRecipients as $recipient) {
                $recipient->update([
                    'status' => 'queued',
                    'bounce_reason' => null,
                ]);
                if ($recipient->ai_draft_id) {
                    CampaignEmailDraft::query()
                        ->whereKey($recipient->ai_draft_id)
                        ->where('status', 'failed')
                        ->update(['status' => 'queued', 'error_message' => null]);
                }
                $recipientIds[] = $recipient->id;
            }
        });

        foreach ($recipientIds as $recipientId) {
            SendCampaignEmailJob::dispatch($campaign->id, $recipientId);
        }

        $count = count($recipientIds);

        return response()->json([
            'message' => "Queued {$count} failed recipient(s) for retry.",
            'retried' => $count,
            'data' => $campaign->fresh(),
        ]);
    }

    public function analytics(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        return response()->json([
            'campaign' => $campaign,
            'summary' => TrackingSummary::from($campaign),
            'rates' => TrackingSummary::from($campaign),
            'failed_recipients_count' => $campaign->recipients()->where('status', 'failed')->count(),
            'recipients' => $campaign->recipients()->latest()->paginate(50),
        ]);
    }

    private function authorizeCampaign(Request $request, Campaign $campaign): void
    {
        if (!$request->user()->canManageRecord((int) $campaign->user_id)) {
            abort(403, 'Forbidden. You do not have access to this campaign.');
        }
    }

    private function scopeOwners($query, User $user, string $column): void
    {
        $ids = $user->accessibleOwnerIds();
        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }
    }

    private function assertSenderAllowed(User $user, int $senderId): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $assigned = $user->senderIdentities()->where('sender_identities.id', $senderId)->exists();
        if (!$assigned) {
            throw ValidationException::withMessages([
                'sender_identity_id' => ['You can only send from a sender identity assigned to you.'],
            ]);
        }
    }

    private function assertTemplateAccessible(User $user, mixed $templateId): void
    {
        if ($templateId === null || $templateId === '') {
            return;
        }

        $template = EmailTemplate::query()->find($templateId);
        if (!$template) {
            throw ValidationException::withMessages([
                'email_template_id' => ['The selected template is not available.'],
            ]);
        }

        $canView = $user->canManageRecord((int) $template->owner_id) || !$template->is_draft;
        if (!$canView) {
            throw ValidationException::withMessages([
                'email_template_id' => ['You do not have access to this template.'],
            ]);
        }
    }

    /**
     * @param  class-string  $model
     * @param  array<int>  $ids
     */
    private function assertOwnedIds(User $user, string $model, array $ids, string $field): void
    {
        if ($ids === []) {
            return;
        }

        $query = $model::query()->whereIn('id', $ids);
        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        if ($query->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages([
                $field => ['One or more selected records are not available to you.'],
            ]);
        }
    }
}
