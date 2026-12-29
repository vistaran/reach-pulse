<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Suppression;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AgentContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,unsubscribed,bounced,complained'],
            'owner_email' => ['nullable', 'email'],
            'group_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Contact::query()->with(['groups:id,name', 'owner:id,email']);

        if (!empty($validated['owner_email'])) {
            $owner = $this->findOwner($validated['owner_email']);
            $query->where('owner_id', $owner->id);
        }

        if (!empty($validated['group_id'])) {
            $query->whereHas('groups', fn ($q) => $q->where('contact_groups.id', $validated['group_id']));
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $page = $query->latest()->paginate((int) ($validated['per_page'] ?? 50));
        $page->getCollection()->transform(fn (Contact $contact) => $this->present($contact));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'owner_email' => ['required', 'email'],
            'group_id' => ['nullable', 'integer'],
            ...$this->contactRules(),
        ]);

        $owner = $this->findOwner($validated['owner_email']);
        $group = $this->findOwnerGroup($validated['group_id'] ?? null, $owner);
        $result = $this->addOne($validated, $owner, $group);

        if ($result['outcome'] === 'suppressed') {
            throw ValidationException::withMessages([
                'email' => ['This address is suppressed and was not added.'],
            ]);
        }

        if ($result['outcome'] === 'duplicate') {
            throw ValidationException::withMessages([
                'email' => ['A contact with this email already exists.'],
            ]);
        }

        return response()->json(['data' => $result['contact']], 201);
    }

    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'owner_email' => ['required', 'email'],
            'group_id' => ['nullable', 'integer'],
            'contacts' => ['required', 'array', 'min:1', 'max:500'],
            'contacts.*' => ['array'],
        ]);

        foreach ($validated['contacts'] as $index => $contact) {
            validator($contact, $this->contactRules(requiredEmail: false))->validate();
            if (empty($contact['email']) || !is_string($contact['email'])) {
                continue;
            }
        }

        $owner = $this->findOwner($validated['owner_email']);
        $group = $this->findOwnerGroup($validated['group_id'] ?? null, $owner);

        $report = [
            'total' => count($validated['contacts']),
            'imported' => 0,
            'duplicates' => 0,
            'invalid_emails' => 0,
            'suppressed' => 0,
            'results' => [],
        ];
        $seen = [];

        foreach ($validated['contacts'] as $contact) {
            $email = strtolower(trim((string) ($contact['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $report['invalid_emails']++;
                $report['results'][] = ['email' => $contact['email'] ?? null, 'outcome' => 'invalid'];
                continue;
            }

            if (isset($seen[$email])) {
                $report['duplicates']++;
                $report['results'][] = ['email' => $email, 'outcome' => 'duplicate'];
                continue;
            }
            $seen[$email] = true;

            $result = $this->addOne($contact, $owner, $group);
            $report[$result['outcome'] === 'created' ? 'imported' : ($result['outcome'] === 'suppressed' ? 'suppressed' : 'duplicates')]++;
            $report['results'][] = [
                'email' => $email,
                'outcome' => $result['outcome'],
                'id' => $result['contact']['id'] ?? null,
            ];
        }

        return response()->json($report);
    }

    public function addToGroup(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        $validated = $request->validate([
            'contact_ids' => ['array'],
            'contact_ids.*' => ['integer'],
            'emails' => ['array'],
            'emails.*' => ['email'],
        ]);

        $ids = $validated['contact_ids'] ?? [];
        $emails = array_map(fn ($email) => strtolower(trim($email)), $validated['emails'] ?? []);
        if ($ids === [] && $emails === []) {
            throw ValidationException::withMessages([
                'contact_ids' => ['Provide contact_ids or emails.'],
            ]);
        }

        $contacts = Contact::query()
            ->where(function ($query) use ($ids, $emails) {
                if ($ids !== []) {
                    $query->whereIn('id', $ids);
                }
                if ($emails !== []) {
                    $method = $ids === [] ? 'where' : 'orWhere';
                    $query->{$method}(function ($emailQuery) use ($emails) {
                        foreach ($emails as $index => $email) {
                            $emailQuery->{$index === 0 ? 'whereRaw' : 'orWhereRaw'}('LOWER(email) = ?', [$email]);
                        }
                    });
                }
            })
            ->get();

        $added = [];
        $skipped = [];
        foreach ($contacts as $contact) {
            if ((int) $contact->owner_id !== (int) $contactGroup->owner_id) {
                $skipped[] = ['id' => $contact->id, 'email' => $contact->email, 'reason' => 'owner_mismatch'];
                continue;
            }
            if (Suppression::isSuppressed($contact->email) || $contact->status !== 'active' || $contact->consent_status !== 'opted_in') {
                $skipped[] = ['id' => $contact->id, 'email' => $contact->email, 'reason' => 'not_mailable'];
                continue;
            }
            $contactGroup->contacts()->syncWithoutDetaching([$contact->id]);
            $added[] = ['id' => $contact->id, 'email' => $contact->email];
        }

        return response()->json([
            'group_id' => $contactGroup->id,
            'added' => $added,
            'skipped' => $skipped,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function contactRules(bool $requiredEmail = true): array
    {
        return [
            'email' => [$requiredEmail ? 'required' : 'nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'company' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{outcome: string, contact: array<string, mixed>|null}
     */
    private function addOne(array $input, User $owner, ?ContactGroup $group): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));

        if (Suppression::isSuppressed($email)) {
            return ['outcome' => 'suppressed', 'contact' => null];
        }

        $existing = Contact::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing && !$existing->trashed()) {
            if ($group) {
                $existing->groups()->syncWithoutDetaching([$group->id]);
            }

            return ['outcome' => 'duplicate', 'contact' => $this->present($existing->load('groups:id,name', 'owner:id,email'))];
        }

        if ($existing && (int) $existing->owner_id !== (int) $owner->id) {
            return ['outcome' => 'duplicate', 'contact' => $this->present($existing->load('groups:id,name', 'owner:id,email'))];
        }

        $attributes = [
            'owner_id' => $existing?->owner_id ?? $owner->id,
            'email' => $email,
            'first_name' => $input['first_name'] ?? null,
            'last_name' => $input['last_name'] ?? null,
            'company' => $input['company'] ?? null,
            'job_title' => $input['job_title'] ?? null,
            'phone' => $input['phone'] ?? null,
            'website' => $input['website'] ?? null,
            'country' => $input['country'] ?? null,
            'city' => $input['city'] ?? null,
            'status' => 'active',
            'consent_status' => 'opted_in',
            'consent_source' => 'agent_api',
            'consent_timestamp' => now(),
        ];

        if ($existing) {
            $existing->restore();
            $existing->update($attributes);
            $contact = $existing;
        } else {
            $contact = Contact::create($attributes);
        }

        if ($group) {
            $contact->groups()->syncWithoutDetaching([$group->id]);
        }

        return ['outcome' => 'created', 'contact' => $this->present($contact->load('groups:id,name', 'owner:id,email'))];
    }

    private function findOwner(string $email): User
    {
        $owner = User::query()
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->where('status', 'active')
            ->first();

        if (!$owner) {
            throw ValidationException::withMessages([
                'owner_email' => ['No active user exists with this email.'],
            ]);
        }

        return $owner;
    }

    private function findOwnerGroup(?int $groupId, User $owner): ?ContactGroup
    {
        if (!$groupId) {
            return null;
        }

        $group = ContactGroup::query()
            ->whereKey($groupId)
            ->where('owner_id', $owner->id)
            ->first();

        if (!$group) {
            throw ValidationException::withMessages([
                'group_id' => ['The group does not exist for this owner.'],
            ]);
        }

        return $group;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Contact $contact): array
    {
        return [
            'id' => $contact->id,
            'email' => $contact->email,
            'first_name' => $contact->first_name,
            'last_name' => $contact->last_name,
            'company' => $contact->company,
            'job_title' => $contact->job_title,
            'status' => $contact->status,
            'consent_status' => $contact->consent_status,
            'owner_email' => $contact->owner?->email,
            'groups' => $contact->groups->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
            ])->values(),
        ];
    }
}
