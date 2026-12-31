<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Suppression;
use App\Services\ContactImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Contact::with('groups:id,name');
        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($groupId = $request->query('group_id')) {
            if ($groupId === 'none') {
                $query->whereDoesntHave('groups');
            } elseif (is_numeric($groupId)) {
                $query->whereHas('groups', fn ($q) => $q->where('contact_groups.id', (int) $groupId));
            }
        }

        return response()->json($query->latest()->paginate(25));
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $validated = $request->validate([
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email'],
            'company' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'group_ids' => ['array'],
            'group_ids.*' => [Rule::exists('contact_groups', 'id')->whereNull('deleted_at')],
        ]);

        $this->assertGroupsAccessible($request->user(), $validated['group_ids'] ?? []);

        $email = $validated['email'];
        $existing = Contact::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing && !$existing->trashed()) {
            throw ValidationException::withMessages([
                'email' => ['The email has already been taken.'],
            ]);
        }

        $isSuppressed = Suppression::isSuppressed($email);

        $attributes = [
            ...$validated,
            'email' => $email,
            'owner_id' => $request->user()->id,
            'status' => $isSuppressed ? 'unsubscribed' : 'active',
            'consent_status' => $isSuppressed ? 'opted_out' : 'opted_in',
            'consent_source' => 'manual_entry',
            'consent_timestamp' => now(),
        ];

        if ($existing && $existing->trashed()) {
            if (!$request->user()->canManageRecord((int) $existing->owner_id)) {
                throw ValidationException::withMessages([
                    'email' => ['A contact with this email already exists.'],
                ]);
            }

            $existing->restore();
            $existing->update([
                ...$attributes,
                'owner_id' => $existing->owner_id,
            ]);
            $contact = $existing;
        } else {
            $contact = Contact::create($attributes);
        }

        if (!empty($validated['group_ids'])) {
            $contact->groups()->sync($validated['group_ids']);
        }

        return response()->json(['data' => $contact->load('groups:id,name')], 201);
    }

    public function update(Request $request, Contact $contact): JsonResponse
    {
        if (!$request->user()->canManageRecord((int) $contact->owner_id)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        $request->merge([
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $validated = $request->validate([
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email'],
            'company' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'group_ids' => ['array'],
            'group_ids.*' => [Rule::exists('contact_groups', 'id')->whereNull('deleted_at')],
        ]);

        $this->assertGroupsAccessible($request->user(), $validated['group_ids'] ?? []);

        $email = $validated['email'];
        $duplicate = Contact::withTrashed()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('id', '!=', $contact->id)
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'email' => ['The email has already been taken.'],
            ]);
        }

        $attributes = [
            ...$validated,
            'email' => $email,
        ];
        unset($attributes['group_ids']);

        if ($email !== strtolower($contact->email) && Suppression::isSuppressed($email)) {
            $attributes['status'] = 'unsubscribed';
            $attributes['consent_status'] = 'opted_out';
        }

        $contact->update($attributes);

        if (array_key_exists('group_ids', $validated)) {
            $contact->groups()->sync($validated['group_ids'] ?? []);
        }

        return response()->json(['data' => $contact->fresh()->load('groups:id,name')]);
    }

    public function importCsv(Request $request, ContactImportService $importService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
            'group_id' => ['nullable', Rule::exists('contact_groups', 'id')->whereNull('deleted_at')],
        ]);

        $groupId = $request->input('group_id');
        if ($groupId) {
            $this->assertGroupsAccessible($request->user(), [(int) $groupId]);
        }

        try {
            $report = $importService->importFile(
                $request->file('file'),
                $request->user(),
                $groupId ? (int) $groupId : null
            );

            return response()->json(['report' => $report]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        if (!$request->user()->canManageRecord((int) $contact->owner_id)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }

        $contact->delete();
        return response()->json(['message' => 'Contact deleted.']);
    }

    /**
     * @param  array<int>  $groupIds
     */
    private function assertGroupsAccessible($user, array $groupIds): void
    {
        if ($groupIds === []) {
            return;
        }

        $query = ContactGroup::query()->whereIn('id', $groupIds);
        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        if ($query->count() !== count(array_unique($groupIds))) {
            abort(403, 'Forbidden. One or more groups are not available to you.');
        }
    }
}
