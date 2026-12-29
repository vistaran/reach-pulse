<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliverabilityAlert;
use App\Models\SendingDomain;
use App\Services\Deliverability\DnsHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliverabilityController extends Controller
{
    public function domains(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SendingDomain::with(['healthChecks' => fn ($q) => $q->latest()->limit(1)])->get(),
            'alerts' => DeliverabilityAlert::query()
                ->visibleTo($request->user())
                ->where('is_resolved', false)
                ->latest()
                ->get(),
        ]);
    }

    public function checkDomain(SendingDomain $sendingDomain, DnsHealthService $dnsHealthService): JsonResponse
    {
        $check = $dnsHealthService->checkDomain($sendingDomain);

        return response()->json([
            'domain' => $sendingDomain->fresh(),
            'check' => $check,
        ]);
    }

    public function resolveAlert(Request $request, DeliverabilityAlert $alert): JsonResponse
    {
        if (!$alert->isVisibleTo($request->user())) {
            abort(403, 'Forbidden. You do not have access to this alert.');
        }

        $alert->update(['is_resolved' => true, 'resolved_at' => now()]);
        return response()->json(['data' => $alert->fresh()]);
    }
}
