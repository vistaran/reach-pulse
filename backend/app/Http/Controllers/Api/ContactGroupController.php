<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = ContactGroup::withCount('contacts');
        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $query->whereIn('owner_id', $ownerIds);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $group = ContactGroup::create([
            'owner_id' => $request->user()->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json(['data' => $group], 201);
    }

    public function contacts(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        $this->authorizeGroup($request, $contactGroup);

        return response()->json([
            'data' => $contactGroup->contacts()->select('contacts.id', 'first_name', 'last_name', 'email', 'status')->get(),
        ]);
    }

    public function addContacts(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        $this->authorizeGroup($request, $contactGroup);

        $validated = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1'],
            'contact_ids.*' => ['exists:contacts,id'],
        ]);

        $contacts = Contact::query()->whereIn('id', $validated['contact_ids'])->get();
        foreach ($contacts as $contact) {
            if (!$request->user()->canManageRecord((int) $contact->owner_id)) {
                abort(403, 'Forbidden. You do not have access to one or more contacts.');
            }
        }

        $contactGroup->contacts()->syncWithoutDetaching($validated['contact_ids']);

        return response()->json([
            'message' => 'Contacts added to group.',
            'contacts_count' => $contactGroup->contacts()->count(),
        ]);
    }

    public function removeContact(Request $request, ContactGroup $contactGroup, Contact $contact): JsonResponse
    {
        $this->authorizeGroup($request, $contactGroup);
        if (!$request->user()->canManageRecord((int) $contact->owner_id)) {
            abort(403, 'Forbidden. You do not have access to this contact.');
        }
        $contactGroup->contacts()->detach($contact->id);

        return response()->json([
            'message' => 'Contact removed from group.',
            'contacts_count' => $contactGroup->contacts()->count(),
        ]);
    }

    public function destroy(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        $this->authorizeGroup($request, $contactGroup);
        $contactGroup->delete();
        return response()->json(['message' => 'Group deleted.']);
    }

    private function authorizeGroup(Request $request, ContactGroup $contactGroup): void
    {
        if (!$request->user()->canManageRecord((int) $contactGroup->owner_id)) {
            abort(403, 'Forbidden. You do not have access to this group.');
        }
    }
}
