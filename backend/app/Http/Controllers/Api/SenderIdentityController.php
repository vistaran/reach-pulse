<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AwsSesAccount;
use App\Models\SenderIdentity;
use App\Models\User;
use App\Services\Ses\SesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SenderIdentityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = SenderIdentity::with(['awsSesAccount:id,name,region', 'sendingDomain:id,domain,health_score', 'users:id,name,email']);

        if ($user->isEmployee()) {
            $query->whereHas('users', fn ($q) => $q->where('users.id', $user->id));
        }

        return response()->json([
            'data' => $query->latest()->get(),
        ]);
    }

    public function store(Request $request, SesService $sesService): JsonResponse
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);
        if ($request->filled('reply_to_email')) {
            $request->merge([
                'reply_to_email' => strtolower(trim((string) $request->input('reply_to_email'))),
            ]);
        }

        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email'],
            'reply_to_email' => ['nullable', 'email'],
            'daily_limit' => ['integer', 'min:1', 'max:100000'],
            'user_ids' => ['array'],
            'user_ids.*' => [Rule::exists('users', 'id')->whereNull('deleted_at')],
        ]);

        if (SenderIdentity::withTrashed()->whereRaw('LOWER(email) = ?', [$validated['email']])->exists()) {
            throw ValidationException::withMessages([
                'email' => ['The email has already been taken.'],
            ]);
        }

        $user = $request->user();
        $userIds = $this->resolveAssignedUserIds($user, $validated['user_ids'] ?? []);

        $sesAccount = AwsSesAccount::where('is_default', true)->firstOrFail();
        $verifyResult = $sesService->verifyEmailIdentity($sesAccount, $validated['email']);

        $sender = SenderIdentity::create([
            'aws_ses_account_id' => $sesAccount->id,
            'display_name' => $validated['display_name'],
            'email' => $validated['email'],
            'reply_to_email' => $validated['reply_to_email'] ?? $validated['email'],
            'daily_limit' => $validated['daily_limit'] ?? 1000,
            'verification_status' => $verifyResult['verification_status'] ?? 'pending',
            'status' => 'active',
        ]);

        $sender->users()->sync($userIds);

        return response()->json([
            'message' => 'Sender identity added. It will be verified in a few minutes.',
            'data' => $sender->load('users:id,name,email'),
        ], 201);
    }

    public function verify(Request $request, SenderIdentity $senderIdentity, SesService $sesService): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee() && !$senderIdentity->users()->where('users.id', $user->id)->exists()) {
            abort(403, 'Forbidden. This sender identity is not assigned to you.');
        }

        $result = $sesService->getIdentityStatus($senderIdentity->awsSesAccount, $senderIdentity->email);

        if ($result['success']) {
            $senderIdentity->update([
                'verification_status' => $result['verification_status'] ?? $senderIdentity->verification_status,
                'dkim_status' => $result['dkim_status'] ?? $senderIdentity->dkim_status,
            ]);
        }

        return response()->json([
            'data' => $senderIdentity->fresh(),
            'ses_result' => $result,
        ]);
    }

    public function destroy(SenderIdentity $senderIdentity): JsonResponse
    {
        $senderIdentity->delete();
        return response()->json(['message' => 'Sender identity deleted.']);
    }

    /**
     * @param  array<int, mixed>  $userIds
     * @return array<int>
     */
    private function resolveAssignedUserIds(User $user, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [(int) $user->id];
        }

        if ($user->isSuperAdmin()) {
            return $userIds;
        }

        $allowed = $user->accessibleOwnerIds() ?? [];
        foreach ($userIds as $userId) {
            if (!in_array($userId, $allowed, true)) {
                throw ValidationException::withMessages([
                    'user_ids' => ['You can only assign sender identities to yourself or your team.'],
                ]);
            }
        }

        return $userIds;
    }
}
