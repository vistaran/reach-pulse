<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesCampaignAccess;
use App\Http\Controllers\Controller;
use App\Jobs\GeneratePersonalisedEmailJob;
use App\Jobs\ResearchCompanyJob;
use App\Models\Campaign;
use App\Models\CampaignAttachment;
use App\Models\CampaignEmailDraft;
use App\Models\CompanyResearch;
use App\Services\Campaign\ApprovedDraftDispatchService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CampaignEmailDraftController extends Controller
{
    use AuthorizesCampaignAccess;

    public function index(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);
        $query = CampaignEmailDraft::query()
            ->where('campaign_id', $campaign->id)
            ->with([
                'contact:id,first_name,last_name,email,company,job_title,city,country',
                'companyResearch:id,company_name,website,industry,confidence,research_status,research_data,source_urls,error_message',
                'recipient:id,ai_draft_id,status,sent_at,open_count,click_count',
                'attachments:id,campaign_id,campaign_email_draft_id,original_name,mime_type,size_bytes',
                'campaign.attachments:id,campaign_id,original_name,mime_type,size_bytes',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $page = $query->orderBy('id')->paginate(min(20, (int) $request->query('per_page', 10)));
        $items = collect($page->items());
        $contactIds = $items->pluck('contact_id')->filter()->unique()->values()->all();

        $contactAttachments = $contactIds === []
            ? collect()
            : CampaignAttachment::query()
                ->where('campaign_id', $campaign->id)
                ->whereNull('campaign_email_draft_id')
                ->whereIn('contact_id', $contactIds)
                ->orderBy('id')
                ->get(['id', 'campaign_id', 'contact_id', 'original_name', 'mime_type', 'size_bytes'])
                ->groupBy('contact_id');

        $items->each(function ($draft) use ($contactAttachments) {
            $draft->setAttribute(
                'contact_attachments',
                ($contactAttachments->get($draft->contact_id) ?? collect())->values()
            );
        });

        return response()->json($page);
    }

    public function show(Request $request, CampaignEmailDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);

        $draft->load([
            'contact',
            'companyResearch',
            'recipient',
            'approver:id,name',
            'attachments:id,campaign_id,campaign_email_draft_id,original_name,mime_type,size_bytes',
            'campaign.attachments:id,campaign_id,original_name,mime_type,size_bytes',
        ]);

        $contactAttachments = CampaignAttachment::query()
            ->where('campaign_id', $draft->campaign_id)
            ->whereNull('campaign_email_draft_id')
            ->where('contact_id', $draft->contact_id)
            ->orderBy('id')
            ->get(['id', 'campaign_id', 'contact_id', 'original_name', 'mime_type', 'size_bytes']);

        $draft->setAttribute('contact_attachments', $contactAttachments);

        return response()->json([
            'data' => $draft,
        ]);
    }

    public function update(Request $request, CampaignEmailDraft $draft, HtmlSanitizer $sanitizer): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        if (in_array($draft->status, ['queued', 'sent'], true)) {
            return response()->json(['message' => 'This draft has already been queued for sending.'], 422);
        }

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'email_body' => ['required', 'string', 'max:50000'],
        ]);

        $body = $sanitizer->sanitizeEmailTemplate($validated['email_body']);
        if (trim(strip_tags($body)) === '') {
            return response()->json(['message' => 'The email body is empty after safety checks.'], 422);
        }

        $versions = $draft->versions ?? [];
        $versions[] = [
            'subject' => $draft->subject,
            'email_body' => $draft->email_body,
            'source' => 'employee',
            'saved_at' => now()->toIso8601String(),
        ];

        $draft->update([
            'subject' => $validated['subject'],
            'email_body' => $body,
            'versions' => $versions,
            'human_edited' => true,
            'status' => 'ready',
            'error_message' => null,
        ]);

        return response()->json(['data' => $draft->fresh()]);
    }

    public function approve(Request $request, CampaignEmailDraft $draft, ApprovedDraftDispatchService $sender): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        $updated = $sender->queue($draft, $request->user());

        return response()->json([
            'message' => 'Draft approved and queued with the existing Amazon SES sender.',
            'data' => $updated,
        ]);
    }

    public function reject(Request $request, CampaignEmailDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        if (in_array($draft->status, ['queued', 'sent'], true)) {
            return response()->json(['message' => 'This draft has already been queued for sending.'], 422);
        }

        $draft->update(['status' => 'rejected']);

        return response()->json(['data' => $draft->fresh()]);
    }

    public function skip(Request $request, CampaignEmailDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        if (in_array($draft->status, ['queued', 'sent'], true)) {
            return response()->json(['message' => 'This draft has already been queued for sending.'], 422);
        }

        $draft->update(['status' => 'skipped']);

        return response()->json(['data' => $draft->fresh()]);
    }

    public function regenerate(Request $request, CampaignEmailDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        if (in_array($draft->campaign->status, ['cancelled', 'completed', 'failed'], true)) {
            return response()->json(['message' => 'This campaign can no longer regenerate drafts.'], 422);
        }
        if (in_array($draft->status, ['queued', 'sent'], true)) {
            return response()->json(['message' => 'This draft has already been queued for sending.'], 422);
        }

        $validated = $request->validate([
            'feedback' => ['required', 'string', 'max:2000'],
        ]);

        $research = $draft->company_research_id ? CompanyResearch::query()->find($draft->company_research_id) : null;
        $draft->update([
            'regeneration_feedback' => $validated['feedback'],
            'error_message' => null,
        ]);

        if ($research && $research->research_status === 'completed') {
            $draft->update(['status' => 'generating']);
            GeneratePersonalisedEmailJob::dispatch($draft->id, $validated['feedback']);
        } else {
            $draft->update(['status' => 'pending']);
            ResearchCompanyJob::dispatch((int) $draft->generation_job_id, (string) $draft->research_key, true);
        }

        return response()->json([
            'message' => 'Regeneration queued. The previous version is kept.',
            'data' => $draft->fresh(),
        ]);
    }

    public function bulkApprove(Request $request, Campaign $campaign, ApprovedDraftDispatchService $sender): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);
        $request->validate([
            'confirm' => ['required', 'accepted'],
        ]);

        $result = $sender->bulkApprove($campaign, $request->user());

        return response()->json([
            'message' => 'Bulk approval queued drafts that passed the AI quality check. Human confirmation was recorded.',
            'queued' => $result['queued'],
            'skipped' => $result['skipped'],
        ]);
    }

    private function authorizeDraft(Request $request, CampaignEmailDraft $draft): void
    {
        $draft->loadMissing('campaign');
        $this->authorizeCampaign($request, $draft->campaign);
    }
}
