<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Suppression;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

        return response()->json($query->latest()->paginate(25));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('contacts', 'email')->whereNull('deleted_at')],
            'company' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'group_ids' => ['array'],
            'group_ids.*' => ['exists:contact_groups,id'],
        ]);

        $this->assertGroupsAccessible($request->user(), $validated['group_ids'] ?? []);

        $email = strtolower(trim($validated['email']));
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

        $trashed = Contact::onlyTrashed()->where('email', $email)->first();
        if ($trashed) {
            $trashed->restore();
            $trashed->update($attributes);
            $contact = $trashed;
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
            'group_ids.*' => ['exists:contact_groups,id'],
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

    public function importCsv(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
            'group_id' => ['nullable', 'exists:contact_groups,id'],
        ]);

        $groupId = $request->input('group_id');
        if ($groupId) {
            $this->assertGroupsAccessible($request->user(), [(int) $groupId]);
        }

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if ($handle === false) {
            return response()->json(['message' => 'Unable to read the CSV file.'], 422);
        }

        try {
            return $this->importCsvHandle($handle, $request->user(), $groupId ? (int) $groupId : null);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function importCsvHandle($handle, User $user, ?int $groupId): JsonResponse
    {
        $ownerId = $user->id;
        $headers = fgetcsv($handle);
        if (!$headers) {
            return response()->json(['message' => 'Empty or invalid CSV file.'], 422);
        }

        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? '';
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $headers);
        $headerCount = count($headers);
        $report = [
            'total_rows' => 0,
            'imported' => 0,
            'duplicates' => 0,
            'invalid_emails' => 0,
            'suppressed' => 0,
        ];

        while (($row = fgetcsv($handle)) !== false) {
            if ($row === [null] || count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $report['total_rows']++;
            if (count($row) > $headerCount) {
                $row = array_slice($row, 0, $headerCount);
            } else {
                $row = array_pad($row, $headerCount, null);
            }
            $data = array_combine($headers, $row);
            if (!is_array($data)) {
                $report['invalid_emails']++;
                continue;
            }
            $email = strtolower(trim($data['email'] ?? ''));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $report['invalid_emails']++;
                continue;
            }

            if (Suppression::isSuppressed($email)) {
                $report['suppressed']++;
                continue;
            }

            $existing = Contact::withTrashed()->where('email', $email)->first();
            if ($existing && !$existing->trashed()) {
                $report['duplicates']++;
                continue;
            }

            if ($existing && !$user->canManageRecord((int) $existing->owner_id)) {
                $report['duplicates']++;
                continue;
            }

            $attributes = [
                'owner_id' => $ownerId,
                'email' => $email,
                'first_name' => $data['first_name'] ?? null,
                'last_name' => $data['last_name'] ?? null,
                'company' => $data['company'] ?? null,
                'job_title' => $data['job_title'] ?? null,
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'country' => $data['country'] ?? null,
                'city' => $data['city'] ?? null,
                'status' => 'active',
                'consent_status' => 'opted_in',
                'consent_source' => 'csv_import',
                'consent_timestamp' => now(),
            ];

            if ($existing) {
                $existing->restore();
                $existing->update($attributes);
                $contact = $existing;
            } else {
                $contact = Contact::create($attributes);
            }

            if ($groupId) {
                $contact->groups()->syncWithoutDetaching([$groupId]);
            }

            $report['imported']++;
        }

        return response()->json(['report' => $report]);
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
