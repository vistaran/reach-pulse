<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignAttachment;
use App\Models\CampaignContactOverride;
use App\Models\CampaignEmailDraft;
use App\Models\Contact;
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
use Illuminate\Support\Facades\Storage;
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
            'sender_identity_id' => ['required', 'exists:sender_identities,id'],
            'email_template_id' => ['nullable', 'exists:email_templates,id'],
            'subject' => ['required', 'string', 'max:255'],
            'preview_text' => ['nullable', 'string', 'max:255'],
            'reply_to_email' => ['nullable', 'email'],
            'cc_emails' => ['nullable', 'array', 'max:10'],
            'cc_emails.*' => ['email'],
            'html_content' => ['required', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'target_group_ids' => ['array'],
            'target_contact_ids' => ['array'],
            'target_contact_ids.*' => ['integer'],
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
        $this->assertOwnedIds($user, Contact::class, $validated['target_contact_ids'] ?? [], 'target_contact_ids');
        $this->assertOwnedIds($user, ContactGroup::class, $validated['exclude_group_ids'] ?? [], 'exclude_group_ids');
        $this->assertOwnedIds($user, ContactSegment::class, $validated['target_segment_ids'] ?? [], 'target_segment_ids');

        $html = $sanitizer->sanitizeEmailTemplate($validated['html_content']);
        if ($html === '') {
            return response()->json(['message' => 'The campaign HTML is empty after safety checks.'], 422);
        }

        if (array_key_exists('cc_emails', $validated)) {
            $validated['cc_emails'] = array_values(array_unique(array_map(
                fn (string $e) => strtolower(trim($e)),
                $validated['cc_emails'] ?? []
            )));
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
            'data' => $campaign->load([
                'senderIdentity:id,display_name,email',
                'user:id,name',
                'template:id,name',
                'attachments:id,campaign_id,original_name,mime_type,size_bytes',
            ]),
        ]);
    }

    public function update(Request $request, Campaign $campaign, HtmlSanitizer $sanitizer): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (!in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true)) {
            return response()->json([
                'message' => 'Only draft, scheduled, paused, or failed campaigns can be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['sometimes', 'in:marketing,outreach,transactional'],
            'sender_identity_id' => ['sometimes', 'required', 'exists:sender_identities,id'],
            'subject' => ['sometimes', 'required', 'string', 'max:255'],
            'preview_text' => ['nullable', 'string', 'max:255'],
            'reply_to_email' => ['nullable', 'email'],
            'cc_emails' => ['sometimes', 'nullable', 'array', 'max:10'],
            'cc_emails.*' => ['email'],
            'html_content' => ['sometimes', 'required', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'target_group_ids' => ['sometimes', 'array'],
            'target_contact_ids' => ['sometimes', 'array'],
            'target_contact_ids.*' => ['integer'],
            'exclude_group_ids' => ['sometimes', 'array'],
            'target_segment_ids' => ['sometimes', 'array'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        if (isset($validated['sender_identity_id'])) {
            $this->assertSenderAllowed($user, (int) $validated['sender_identity_id']);
        }
        if (array_key_exists('target_group_ids', $validated)) {
            $this->assertOwnedIds($user, ContactGroup::class, $validated['target_group_ids'] ?? [], 'target_group_ids');
        }
        if (array_key_exists('target_contact_ids', $validated)) {
            $this->assertOwnedIds($user, Contact::class, $validated['target_contact_ids'] ?? [], 'target_contact_ids');
        }
        if (array_key_exists('exclude_group_ids', $validated)) {
            $this->assertOwnedIds($user, ContactGroup::class, $validated['exclude_group_ids'] ?? [], 'exclude_group_ids');
        }
        if (array_key_exists('target_segment_ids', $validated)) {
            $this->assertOwnedIds($user, ContactSegment::class, $validated['target_segment_ids'] ?? [], 'target_segment_ids');
        }

        if (isset($validated['html_content'])) {
            $html = $sanitizer->sanitizeEmailTemplate($validated['html_content']);
            if ($html === '') {
                return response()->json(['message' => 'The campaign HTML is empty after safety checks.'], 422);
            }
            $validated['html_content'] = $html;
        }

        if (array_key_exists('scheduled_at', $validated) && in_array($campaign->status, ['draft', 'scheduled'], true)) {
            $validated['status'] = !empty($validated['scheduled_at']) ? 'scheduled' : 'draft';
        }

        if (array_key_exists('cc_emails', $validated)) {
            $validated['cc_emails'] = array_values(array_unique(array_map(
                fn (string $e) => strtolower(trim($e)),
                $validated['cc_emails'] ?? []
            )));
        }

        $campaign->update($validated);

        return response()->json([
            'data' => $campaign->fresh()->load([
                'senderIdentity:id,display_name,email',
                'user:id,name',
                'template:id,name',
                'attachments:id,campaign_id,original_name,mime_type,size_bytes',
            ]),
        ]);
    }

    public function destroy(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        if (!in_array($campaign->status, ['draft', 'scheduled', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Only draft, scheduled, or cancelled campaigns can be deleted.',
            ], 422);
        }

        $attachments = CampaignAttachment::query()
            ->where('campaign_id', $campaign->id)
            ->get();

        foreach ($attachments as $attachment) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

        $campaign->delete();

        return response()->json(['message' => 'Campaign deleted.']);
    }

    public function toggleExcludeContact(Request $request, Campaign $campaign, Contact $contact): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        $ownerIds = $request->user()->accessibleOwnerIds();
        if ($ownerIds !== null && !in_array((int) $contact->owner_id, $ownerIds, true)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        if (!in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true)) {
            return response()->json([
                'message' => 'Contacts cannot be excluded or included for this campaign status.',
            ], 422);
        }

        if ($campaign->recipients()->where('contact_id', $contact->id)->exists()) {
            return response()->json([
                'message' => 'This contact has already been queued as a recipient.',
            ], 422);
        }

        $excluded = array_values(array_unique(array_map('intval', $campaign->excluded_contact_ids ?? [])));
        $contactId = (int) $contact->id;

        if (in_array($contactId, $excluded, true)) {
            $excluded = array_values(array_filter($excluded, fn ($id) => $id !== $contactId));
            $isExcluded = false;
        } else {
            $excluded[] = $contactId;
            $isExcluded = true;
        }

        $campaign->update(['excluded_contact_ids' => $excluded]);

        return response()->json([
            'excluded' => $isExcluded,
            'excluded_contact_ids' => $excluded,
        ]);
    }

    public function saveContactOverride(Request $request, Campaign $campaign, Contact $contact, HtmlSanitizer $sanitizer): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        $ownerIds = $request->user()->accessibleOwnerIds();
        if ($ownerIds !== null && !in_array((int) $contact->owner_id, $ownerIds, true)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        if (!in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true)) {
            return response()->json([
                'message' => 'Contact emails cannot be edited for this campaign status.',
            ], 422);
        }

        if ($campaign->recipients()->where('contact_id', $contact->id)->exists()) {
            return response()->json([
                'message' => 'This contact has already been queued as a recipient.',
            ], 422);
        }

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'html_content' => ['required', 'string'],
        ]);

        $html = $sanitizer->sanitizeEmailTemplate($validated['html_content']);
        if (trim(strip_tags($html)) === '') {
            return response()->json(['message' => 'The email HTML is empty after safety checks.'], 422);
        }

        $override = CampaignContactOverride::updateOrCreate(
            [
                'campaign_id' => $campaign->id,
                'contact_id' => $contact->id,
            ],
            [
                'subject' => trim($validated['subject']),
                'html_content' => $html,
            ]
        );

        return response()->json(['data' => $override]);
    }

    public function deleteContactOverride(Request $request, Campaign $campaign, Contact $contact): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        $ownerIds = $request->user()->accessibleOwnerIds();
        if ($ownerIds !== null && !in_array((int) $contact->owner_id, $ownerIds, true)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        if (!in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true)) {
            return response()->json([
                'message' => 'Contact emails cannot be reset for this campaign status.',
            ], 422);
        }

        CampaignContactOverride::query()
            ->where('campaign_id', $campaign->id)
            ->where('contact_id', $contact->id)
            ->delete();

        return response()->json(['message' => 'Reverted to default campaign email.']);
    }

    public function contacts(Request $request, Campaign $campaign, CampaignSendingService $service): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);

        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);
        $search = trim((string) $request->query('q', ''));
        $attachmentFilter = (string) $request->query('attachment_filter', 'all');
        $statusFilter = (string) $request->query('status_filter', 'all');
        $hasRecipients = $campaign->recipients()->exists();

        if ($hasRecipients) {
            $query = $campaign->recipients()
                ->with('contact:id,first_name,last_name,email,company,job_title')
                ->orderBy('id');

            if ($statusFilter !== '' && $statusFilter !== 'all') {
                $query->where('status', $statusFilter);
            }

            if ($attachmentFilter === 'with_attachments' || $attachmentFilter === 'without_attachments') {
                $method = $attachmentFilter === 'with_attachments' ? 'whereExists' : 'whereNotExists';
                $query->{$method}(function ($sub) use ($campaign) {
                    $sub->selectRaw('1')
                        ->from('campaign_attachments')
                        ->where('campaign_attachments.campaign_id', $campaign->id)
                        ->where(function ($match) {
                            $match->whereColumn('campaign_attachments.contact_id', 'campaign_recipients.contact_id')
                                ->orWhereColumn('campaign_attachments.campaign_email_draft_id', 'campaign_recipients.ai_draft_id');
                        });
                });
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('email', 'like', "%{$search}%")
                        ->orWhereHas('contact', function ($cq) use ($search) {
                            $cq->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('company', 'like', "%{$search}%");
                        });
                });
            }

            $page = $query->paginate($perPage);
            $items = collect($page->items());
            $contactIds = $items->pluck('contact_id')->filter()->unique()->values()->all();
            $draftIds = $items->pluck('ai_draft_id')->filter()->unique()->values()->all();

            $attachments = CampaignAttachment::query()
                ->where('campaign_id', $campaign->id)
                ->where(function ($q) use ($contactIds, $draftIds) {
                    if ($contactIds !== []) {
                        $q->whereIn('contact_id', $contactIds);
                    }
                    if ($draftIds !== []) {
                        $method = $contactIds !== [] ? 'orWhereIn' : 'whereIn';
                        $q->{$method}('campaign_email_draft_id', $draftIds);
                    }
                    if ($contactIds === [] && $draftIds === []) {
                        $q->whereRaw('0 = 1');
                    }
                })
                ->orderBy('id')
                ->get(['id', 'campaign_id', 'campaign_email_draft_id', 'contact_id', 'original_name', 'mime_type', 'size_bytes']);

            $byContact = $attachments->whereNotNull('contact_id')->groupBy('contact_id');
            $byDraft = $attachments->whereNotNull('campaign_email_draft_id')->groupBy('campaign_email_draft_id');

            $rows = $items->map(function ($recipient) use ($byContact, $byDraft) {
                $contact = $recipient->contact;
                $contactAtts = $recipient->contact_id ? ($byContact->get($recipient->contact_id) ?? collect()) : collect();
                $draftAtts = $recipient->ai_draft_id ? ($byDraft->get($recipient->ai_draft_id) ?? collect()) : collect();

                return [
                    'id' => $recipient->contact_id,
                    'recipient_id' => $recipient->id,
                    'first_name' => $contact?->first_name,
                    'last_name' => $contact?->last_name,
                    'email' => $recipient->email,
                    'company' => $contact?->company,
                    'job_title' => $contact?->job_title,
                    'recipient_status' => $recipient->status,
                    'is_excluded' => false,
                    'bounce_reason' => $recipient->bounce_reason,
                    'open_count' => $recipient->open_count ?? 0,
                    'click_count' => $recipient->click_count ?? 0,
                    'ai_draft_id' => $recipient->ai_draft_id,
                    'custom_subject' => $recipient->subject_override,
                    'custom_html' => $recipient->html_override,
                    'has_custom_email' => !empty($recipient->subject_override) || !empty($recipient->html_override),
                    'attachments' => $contactAtts->merge($draftAtts)->unique('id')->values(),
                ];
            });
        } else {
            $excludedIds = array_values(array_filter(array_map('intval', $campaign->excluded_contact_ids ?? [])));
            $query = $service->resolveEligibleContactsQuery($campaign, false)
                ->select(['id', 'first_name', 'last_name', 'email', 'company', 'job_title'])
                ->orderBy('id');

            if ($statusFilter === 'skipped') {
                if ($excludedIds === []) {
                    $query->whereRaw('0 = 1');
                } else {
                    $query->whereIn('id', $excludedIds);
                }
            } elseif ($statusFilter === 'included' && $excludedIds !== []) {
                $query->whereNotIn('id', $excludedIds);
            }

            if ($attachmentFilter === 'with_attachments' || $attachmentFilter === 'without_attachments') {
                $method = $attachmentFilter === 'with_attachments' ? 'whereExists' : 'whereNotExists';
                $query->{$method}(function ($sub) use ($campaign) {
                    $sub->selectRaw('1')
                        ->from('campaign_attachments')
                        ->where('campaign_attachments.campaign_id', $campaign->id)
                        ->where(function ($match) use ($campaign) {
                            $match->whereColumn('campaign_attachments.contact_id', 'contacts.id');
                            if ($campaign->uses_ai_personalization) {
                                $match->orWhereIn('campaign_attachments.campaign_email_draft_id', function ($draftSub) use ($campaign) {
                                    $draftSub->select('id')
                                        ->from('campaign_email_drafts')
                                        ->where('campaign_id', $campaign->id)
                                        ->whereColumn('contact_id', 'contacts.id');
                                });
                            }
                        });
                });
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('email', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('company', 'like', "%{$search}%");
                });
            }

            $page = $query->paginate($perPage);
            $items = collect($page->items());
            $contactIds = $items->pluck('id')->all();

            $draftsByContact = ($campaign->uses_ai_personalization && $contactIds !== [])
                ? CampaignEmailDraft::query()
                    ->where('campaign_id', $campaign->id)
                    ->whereIn('contact_id', $contactIds)
                    ->get(['id', 'contact_id'])
                    ->keyBy('contact_id')
                : collect();

            $draftIds = $draftsByContact->pluck('id')->filter()->values()->all();

            $attachments = $contactIds === []
                ? collect()
                : CampaignAttachment::query()
                    ->where('campaign_id', $campaign->id)
                    ->where(function ($q) use ($contactIds, $draftIds) {
                        $q->whereIn('contact_id', $contactIds);
                        if ($draftIds !== []) {
                            $q->orWhereIn('campaign_email_draft_id', $draftIds);
                        }
                    })
                    ->orderBy('id')
                    ->get(['id', 'campaign_id', 'campaign_email_draft_id', 'contact_id', 'original_name', 'mime_type', 'size_bytes']);

            $byContact = $attachments->whereNotNull('contact_id')->groupBy('contact_id');
            $byDraft = $attachments->whereNotNull('campaign_email_draft_id')->groupBy('campaign_email_draft_id');

            $overridesByContact = $contactIds === []
                ? collect()
                : CampaignContactOverride::query()
                    ->where('campaign_id', $campaign->id)
                    ->whereIn('contact_id', $contactIds)
                    ->get()
                    ->keyBy('contact_id');

            $rows = $items->map(function ($contact) use ($byContact, $byDraft, $draftsByContact, $excludedIds, $overridesByContact) {
                $draft = $draftsByContact->get($contact->id);
                $contactAtts = $byContact->get($contact->id) ?? collect();
                $draftAtts = $draft ? ($byDraft->get($draft->id) ?? collect()) : collect();
                $override = $overridesByContact->get($contact->id);

                return [
                    'id' => $contact->id,
                    'recipient_id' => null,
                    'first_name' => $contact->first_name,
                    'last_name' => $contact->last_name,
                    'email' => $contact->email,
                    'company' => $contact->company,
                    'job_title' => $contact->job_title,
                    'recipient_status' => null,
                    'is_excluded' => in_array((int) $contact->id, $excludedIds, true),
                    'bounce_reason' => null,
                    'open_count' => 0,
                    'click_count' => 0,
                    'ai_draft_id' => $draft?->id,
                    'custom_subject' => $override?->subject,
                    'custom_html' => $override?->html_content,
                    'has_custom_email' => $override !== null,
                    'attachments' => $contactAtts->merge($draftAtts)->unique('id')->values(),
                ];
            });
        }

        $contactAttachmentsCount = CampaignAttachment::query()
            ->where('campaign_id', $campaign->id)
            ->where(function ($q) {
                $q->whereNotNull('contact_id')
                    ->orWhereNotNull('campaign_email_draft_id');
            })
            ->count();

        return response()->json([
            ...$page->toArray(),
            'data' => $rows->values(),
            'mode' => $hasRecipients ? 'recipients' : 'drafted',
            'contact_attachments_count' => $contactAttachmentsCount,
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
        $campaign->recipients()
            ->whereIn('status', ['queued', 'pending'])
            ->update(['status' => 'skipped']);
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

        if (in_array($campaign->status, ['queued', 'sending', 'cancelled'], true)) {
            return response()->json([
                'message' => "Cannot retry failed recipients while campaign is {$campaign->status}.",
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
