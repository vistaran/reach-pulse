<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Suppression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuppressionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Suppression::with('sourceCampaign:id,name');

        if ($search = $request->query('search')) {
            $query->where('email', 'like', "%{$search}%");
        }

        if ($reason = $request->query('reason')) {
            $query->where('reason', $reason);
        }

        return response()->json($query->where('status', 'active')->latest()->paginate(25));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'reason' => ['in:hard_bounce,complaint,unsubscribe,manual'],
            'event_details' => ['nullable', 'string'],
        ]);

        $email = strtolower(trim($validated['email']));
        $reason = $validated['reason'] ?? 'manual';

        $suppression = Suppression::updateOrCreate(
            ['email' => $email],
            [
                'reason' => $reason,
                'event_details' => $validated['event_details'] ?? 'Manually suppressed',
                'added_by' => $request->user()->id,
                'status' => 'active',
                'suppressed_at' => now(),
            ]
        );

        $this->markMatchingContacts($email, $reason);

        return response()->json(['data' => $suppression], 201);
    }

    public function destroy(Suppression $suppression): JsonResponse
    {
        $suppression->update(['status' => 'removed']);
        return response()->json(['message' => 'Suppression removed.']);
    }

    private function markMatchingContacts(string $email, string $reason): void
    {
        $updates = match ($reason) {
            'hard_bounce' => ['status' => 'bounced'],
            'complaint' => ['status' => 'complained'],
            default => ['status' => 'unsubscribed', 'consent_status' => 'opted_out'],
        };

        Contact::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', 'active')
            ->update($updates);
    }
}
