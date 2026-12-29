<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AiException;
use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use App\Services\Ai\AiConfig;
use App\Services\Email\AiTemplateGeneratorService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
