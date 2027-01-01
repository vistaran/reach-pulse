<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesCampaignAccess;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignAttachment;
use App\Models\CampaignEmailDraft;
use App\Models\Contact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CampaignAttachmentController extends Controller
{
    use AuthorizesCampaignAccess;

    private const MAX_TOTAL_BYTES = 20 * 1024 * 1024; // 20 MB raw (safe under SES v2 40 MB encoded limit)

    public function storeForCampaign(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (in_array($campaign->status, ['sending', 'completed', 'cancelled'], true)) {
            return response()->json(['message' => 'Attachments cannot be modified for this campaign status.'], 422);
        }

        $file = $this->validateUpload($request);

        $existingBytes = (int) CampaignAttachment::query()
            ->where('campaign_id', $campaign->id)
            ->whereNull('campaign_email_draft_id')
            ->whereNull('contact_id')
            ->sum('size_bytes');

        if ($existingBytes + $file->getSize() > self::MAX_TOTAL_BYTES) {
            return response()->json(['message' => 'Total campaign attachment size cannot exceed 20 MB.'], 422);
        }

        $path = Storage::disk('local')->putFile("campaign-attachments/{$campaign->id}", $file);

        $attachment = CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'contact_id' => null,
            'uploaded_by' => $request->user()->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $file->getSize(),
        ]);

        return response()->json(['data' => $attachment], 201);
    }

    public function storeForContact(Request $request, Campaign $campaign, Contact $contact): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        $ownerIds = $request->user()->accessibleOwnerIds();
        if ($ownerIds !== null && !in_array((int) $contact->owner_id, $ownerIds, true)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        if (in_array($campaign->status, ['sending', 'completed', 'cancelled'], true)) {
            return response()->json(['message' => 'Attachments cannot be modified for this campaign status.'], 422);
        }

        $file = $this->validateUpload($request);

        $existingBytes = (int) CampaignAttachment::query()
            ->where('campaign_id', $campaign->id)
            ->where(function ($q) use ($contact) {
                $q->where(function ($shared) {
                    $shared->whereNull('campaign_email_draft_id')
                        ->whereNull('contact_id');
                })->orWhere('contact_id', $contact->id);
            })
            ->sum('size_bytes');

        if ($existingBytes + $file->getSize() > self::MAX_TOTAL_BYTES) {
            return response()->json(['message' => 'Total attachment size for this contact cannot exceed 20 MB.'], 422);
        }

        $path = Storage::disk('local')->putFile("campaign-attachments/{$campaign->id}/contacts/{$contact->id}", $file);

        $attachment = CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'contact_id' => $contact->id,
            'uploaded_by' => $request->user()->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $file->getSize(),
        ]);

        return response()->json(['data' => $attachment], 201);
    }

    public function storeForDraft(Request $request, CampaignEmailDraft $draft): JsonResponse
    {
        $campaign = $draft->campaign;
        if (!$campaign) {
            return response()->json(['message' => 'Draft campaign not found.'], 404);
        }

        $this->authorizeCampaign($request, $campaign);

        if (in_array($draft->status, ['queued', 'sent'], true)) {
            return response()->json(['message' => 'Attachments cannot be added after a draft is queued or sent.'], 422);
        }

        $file = $this->validateUpload($request);

        $existingBytes = (int) CampaignAttachment::query()
            ->where('campaign_id', $draft->campaign_id)
            ->where(function ($q) use ($draft) {
                $q->where(function ($shared) {
                    $shared->whereNull('campaign_email_draft_id')
                        ->whereNull('contact_id');
                })->orWhere('campaign_email_draft_id', $draft->id);
                if ($draft->contact_id) {
                    $q->orWhere('contact_id', $draft->contact_id);
                }
            })
            ->sum('size_bytes');

        if ($existingBytes + $file->getSize() > self::MAX_TOTAL_BYTES) {
            return response()->json(['message' => 'Total attachment size for this email cannot exceed 20 MB.'], 422);
        }

        $path = Storage::disk('local')->putFile("campaign-attachments/{$draft->campaign_id}/drafts/{$draft->id}", $file);

        $attachment = CampaignAttachment::create([
            'campaign_id' => $draft->campaign_id,
            'campaign_email_draft_id' => $draft->id,
            'uploaded_by' => $request->user()->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $file->getSize(),
        ]);

        return response()->json(['data' => $attachment], 201);
    }

    public function show(Request $request, CampaignAttachment $attachment)
    {
        $campaign = $attachment->campaign;
        if (!$campaign) {
            return response()->json(['message' => 'Attachment campaign not found.'], 404);
        }

        $this->authorizeCampaign($request, $campaign);

        $disk = Storage::disk($attachment->disk);
        if (!$disk->exists($attachment->path)) {
            return response()->json(['message' => 'Attachment file not found.'], 404);
        }

        $content = $disk->get($attachment->path);
        $filename = addcslashes($attachment->original_name, '"\\');

        return response($content, 200, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
            'Content-Length' => (string) strlen($content),
        ]);
    }

    public function destroy(Request $request, CampaignAttachment $attachment): JsonResponse
    {
        $campaign = $attachment->campaign;
        if (!$campaign) {
            return response()->json(['message' => 'Attachment campaign not found.'], 404);
        }

        $this->authorizeCampaign($request, $campaign);

        if ($attachment->campaign_email_draft_id) {
            $draft = $attachment->draft;
            if ($draft && in_array($draft->status, ['queued', 'sent'], true)) {
                return response()->json(['message' => 'Cannot remove attachments from a queued or sent draft.'], 422);
            }
        } elseif (in_array($campaign->status, ['sending', 'completed', 'cancelled'], true)) {
            return response()->json(['message' => 'Attachments cannot be removed for this campaign status.'], 422);
        }

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json(['message' => 'Attachment removed.']);
    }

    private function validateUpload(Request $request)
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:10240',
                'mimes:pdf,doc,docx,xls,xlsx,csv,txt,png,jpg,jpeg,gif,webp,ppt,pptx',
            ],
        ]);

        return $request->file('file');
    }
}
