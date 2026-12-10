<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliverabilityAlert;
use App\Models\SendingDomain;
use App\Services\Deliverability\DnsHealthService;
use Illuminate\Http\JsonResponse;

class DeliverabilityController extends Controller
{
    public function domains(): JsonResponse
    {
        return response()->json([
            'data' => SendingDomain::with(['healthChecks' => fn ($q) => $q->latest()->limit(1)])->get(),
            'alerts' => DeliverabilityAlert::where('is_resolved', false)->latest()->get(),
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

    public function resolveAlert(DeliverabilityAlert $alert): JsonResponse
    {
        $alert->update(['is_resolved' => true, 'resolved_at' => now()]);
        return response()->json(['data' => $alert->fresh()]);
    }
}
