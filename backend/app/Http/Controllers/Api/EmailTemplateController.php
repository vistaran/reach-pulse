<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = EmailTemplate::query();

        if ($user->isEmployee()) {
            // Employees see their own templates + published system/admin templates
            $query->where(function ($q) use ($user) {
                $q->where('owner_id', $user->id)
                  ->orWhere('is_draft', false);
            });
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function store(Request $request): JsonResponse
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

        $template = EmailTemplate::create([
            ...$validated,
            'owner_id' => $request->user()->id,
            'category' => $validated['category'] ?? 'general',
        ]);

        return response()->json(['data' => $template], 201);
    }

    public function update(Request $request, EmailTemplate $emailTemplate): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'subject' => ['nullable', 'string', 'max:255'],
            'html_content' => ['sometimes', 'string'],
            'plain_text_content' => ['nullable', 'string'],
            'design_json' => ['nullable', 'string'],
            'is_draft' => ['boolean'],
        ]);

        $emailTemplate->update($validated);

        return response()->json(['data' => $emailTemplate->fresh()]);
    }

    public function duplicate(Request $request, EmailTemplate $emailTemplate): JsonResponse
    {
        $clone = $emailTemplate->replicate();
        $clone->owner_id = $request->user()->id;
        $clone->name = $emailTemplate->name . ' (Copy)';
        $clone->is_draft = true;
        $clone->save();

        return response()->json(['data' => $clone], 201);
    }

    public function destroy(EmailTemplate $emailTemplate): JsonResponse
    {
        $emailTemplate->delete();
        return response()->json(['message' => 'Template deleted.']);
    }
}
