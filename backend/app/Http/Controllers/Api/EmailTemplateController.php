<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AiException;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\SenderIdentity;
use App\Services\Ai\AiConfig;
use App\Services\Email\AiTemplateGeneratorService;
use App\Services\Ses\SesService;
use App\Services\TemplateRenderService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmailTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = EmailTemplate::query();

        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $query->where(function ($q) use ($ownerIds) {
                $q->whereIn('owner_id', $ownerIds)
                  ->orWhere('is_draft', false);
            });
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function store(Request $request, HtmlSanitizer $sanitizer): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'subject' => ['nullable', 'string', 'max:255'],
            'html_content' => ['required', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'design_json' => ['nullable', 'string'],
            'is_draft' => ['boolean'],
        ]);

        $html = $this->sanitizeTemplateHtml($sanitizer, $validated['html_content']);
        if ($html === null) {
            return response()->json(['message' => 'The template HTML is empty after safety checks.'], 422);
        }

        $template = EmailTemplate::create([
            ...$validated,
            'html_content' => $html,
            'owner_id' => $request->user()->id,
            'category' => $validated['category'] ?? 'general',
        ]);

        return response()->json(['data' => $template], 201);
    }

    public function update(Request $request, EmailTemplate $emailTemplate, HtmlSanitizer $sanitizer): JsonResponse
    {
        $this->authorizeTemplate($request, $emailTemplate);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'subject' => ['nullable', 'string', 'max:255'],
            'html_content' => ['sometimes', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'design_json' => ['nullable', 'string'],
            'is_draft' => ['boolean'],
        ]);

        if (array_key_exists('html_content', $validated)) {
            $html = $this->sanitizeTemplateHtml($sanitizer, $validated['html_content']);
            if ($html === null) {
                return response()->json(['message' => 'The template HTML is empty after safety checks.'], 422);
            }
            $validated['html_content'] = $html;
        }

        $emailTemplate->update($validated);

        return response()->json(['data' => $emailTemplate->fresh()]);
    }

    public function duplicate(Request $request, EmailTemplate $emailTemplate, HtmlSanitizer $sanitizer): JsonResponse
    {
        $user = $request->user();
        $canView = $user->canManageRecord((int) $emailTemplate->owner_id) || !$emailTemplate->is_draft;
        if (!$canView) {
            abort(403, 'Forbidden. You do not have access to this template.');
        }

        $html = $this->sanitizeTemplateHtml($sanitizer, (string) $emailTemplate->html_content);
        if ($html === null) {
            return response()->json(['message' => 'The template HTML is empty after safety checks.'], 422);
        }

        $clone = $emailTemplate->replicate();
        $clone->owner_id = $request->user()->id;
        $clone->name = $emailTemplate->name . ' (Copy)';
        $clone->html_content = $html;
        $clone->is_draft = true;
        $clone->save();

        return response()->json(['data' => $clone], 201);
    }

    public function generate(Request $request, AiTemplateGeneratorService $generator, AiConfig $config): JsonResponse
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'min:3', 'max:4000'],
            'tone' => ['nullable', 'in:professional,friendly,direct,persuasive,casual'],
            'category' => ['nullable', 'string', 'max:100'],
            'existing_html' => ['nullable', 'string', 'max:50000'],
            'provider' => ['nullable', 'in:deepseek,gemini'],
            'model' => ['nullable', 'string', 'max:100'],
        ]);

        if (!empty($validated['provider']) && !$config->providerConfigured($validated['provider'])) {
            return response()->json(['message' => 'The selected AI provider is not configured.'], 422);
        }

        if ($config->configuredProviders() === []) {
            return response()->json(['message' => 'Configure a DeepSeek or Gemini API key in AI Settings before generating templates.'], 422);
        }

        try {
            $generated = $generator->generate(
                prompt: $validated['prompt'],
                tone: $validated['tone'] ?? null,
                category: $validated['category'] ?? null,
                existingHtml: $validated['existing_html'] ?? null,
                provider: $validated['provider'] ?? null,
                model: $validated['model'] ?? null
            );

            return response()->json(['data' => $generated]);
        } catch (AiException $e) {
            $status = match ($e->kind) {
                'rate_limit' => 429,
                'not_configured', 'budget', 'invalid_response' => 422,
                default => 502,
            };

            return response()->json(['message' => $e->getMessage()], $status);
        }
    }

    public function destroy(Request $request, EmailTemplate $emailTemplate): JsonResponse
    {
        $this->authorizeTemplate($request, $emailTemplate);
        $emailTemplate->delete();
        return response()->json(['message' => 'Template deleted.']);
    }

    public function testSend(
        Request $request,
        EmailTemplate $emailTemplate,
        SesService $sesService,
        TemplateRenderService $renderer
    ): JsonResponse {
        $user = $request->user();
        $canView = $user->canManageRecord((int) $emailTemplate->owner_id) || !$emailTemplate->is_draft;
        if (!$canView) {
            abort(403, 'Forbidden. You do not have access to this template.');
        }

        return $this->dispatchTestEmail(
            $request,
            $emailTemplate->subject ?: $emailTemplate->name,
            (string) $emailTemplate->html_content,
            $sesService,
            $renderer
        );
    }

    public function testSendInline(
        Request $request,
        HtmlSanitizer $sanitizer,
        SesService $sesService,
        TemplateRenderService $renderer
    ): JsonResponse {
        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'html_content' => ['required', 'string'],
        ]);

        $html = $this->sanitizeTemplateHtml($sanitizer, $validated['html_content']);
        if ($html === null) {
            return response()->json(['message' => 'The template HTML is empty after safety checks.'], 422);
        }

        return $this->dispatchTestEmail(
            $request,
            $validated['subject'] ?: 'Template Test',
            $html,
            $sesService,
            $renderer
        );
    }

    private function dispatchTestEmail(
        Request $request,
        string $subjectSource,
        string $htmlSource,
        SesService $sesService,
        TemplateRenderService $renderer
    ): JsonResponse {
        $user = $request->user();
        $validated = $request->validate([
            'to_email' => ['required', 'email'],
            'sender_identity_id' => ['required', Rule::exists('sender_identities', 'id')->whereNull('deleted_at')],
        ]);

        $sender = SenderIdentity::with('awsSesAccount')->findOrFail($validated['sender_identity_id']);
        if (!$user->isSuperAdmin() && !$user->senderIdentities()->where('sender_identities.id', $sender->id)->exists()) {
            abort(403, 'Forbidden. You do not have access to this sender identity.');
        }

        if ($sender->status !== 'active' || $sender->verification_status !== 'verified') {
            return response()->json(['message' => 'Selected sender identity is not active and verified.'], 422);
        }

        $sesAccount = $sender->awsSesAccount;
        if (!$sesAccount || !$sesAccount->is_active || !$sesAccount->sending_enabled) {
            return response()->json(['message' => 'The Amazon SES account for this sender is disabled.'], 422);
        }

        $sampleContact = new Contact([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => strtolower(trim($validated['to_email'])),
            'company' => 'Vistaran Technologies',
            'job_title' => 'Operations Manager',
            'website' => 'https://vistaran.com',
        ]);

        $subject = '[TEST] ' . $renderer->render($subjectSource, $sampleContact, null, false);
        $html = $renderer->render($htmlSource, $sampleContact, '#', true);
        $text = trim(html_entity_decode(strip_tags($renderer->render($htmlSource, $sampleContact, '#', false))));

        $result = $sesService->sendEmail(
            account: $sesAccount,
            fromEmail: $sender->email,
            fromName: $sender->display_name,
            toEmail: $validated['to_email'],
            subject: $subject,
            htmlBody: $html,
            textBody: $text,
            replyTo: $sender->reply_to_email
        );

        if (!($result['success'] ?? false)) {
            return response()->json([
                'message' => $result['error_message'] ?? 'Failed to send test email.',
            ], 502);
        }

        return response()->json([
            'message' => "Test email sent to {$validated['to_email']}.",
            'mock' => (bool) ($result['mock'] ?? false),
        ]);
    }

    private function authorizeTemplate(Request $request, EmailTemplate $emailTemplate): void
    {
        if (!$request->user()->canManageRecord((int) $emailTemplate->owner_id)) {
            abort(403, 'Forbidden. You do not have access to this template.');
        }
    }

    private function sanitizeTemplateHtml(HtmlSanitizer $sanitizer, string $html): ?string
    {
        $clean = $sanitizer->sanitizeEmailTemplate($html);

        return $clean === '' ? null : $clean;
    }
}
