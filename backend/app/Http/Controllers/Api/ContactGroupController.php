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

        if ($user->isEmployee()) {
            $query->where('owner_id', $user->id);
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

    public function contacts(ContactGroup $contactGroup): JsonResponse
    {
        return response()->json([
            'data' => $contactGroup->contacts()->select('contacts.id', 'first_name', 'last_name', 'email', 'status')->get(),
        ]);
    }

    public function addContacts(Request $request, ContactGroup $contactGroup): JsonResponse
    {
        $validated = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1'],
            'contact_ids.*' => ['exists:contacts,id'],
        ]);

        $contactGroup->contacts()->syncWithoutDetaching($validated['contact_ids']);

        return response()->json([
            'message' => 'Contacts added to group.',
            'contacts_count' => $contactGroup->contacts()->count(),
        ]);
    }

    public function removeContact(ContactGroup $contactGroup, Contact $contact): JsonResponse
    {
        $contactGroup->contacts()->detach($contact->id);

        return response()->json([
            'message' => 'Contact removed from group.',
            'contacts_count' => $contactGroup->contacts()->count(),
        ]);
    }

    public function destroy(ContactGroup $contactGroup): JsonResponse
    {
        $contactGroup->delete();
        return response()->json(['message' => 'Group deleted.']);
    }
}
