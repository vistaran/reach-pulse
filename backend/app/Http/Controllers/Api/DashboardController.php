<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AwsSesAccount;
use App\Models\Campaign;
use App\Models\DeliverabilityAlert;
use App\Models\SenderIdentity;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $range = $request->query('range', '30d');

        $startDate = match ($range) {
            'today' => Carbon::today(),
            'yesterday' => Carbon::yesterday(),
            '7d' => Carbon::now()->subDays(7),
            '90d' => Carbon::now()->subDays(90),
            default => Carbon::now()->subDays(30),
        };

        $campaignQuery = Campaign::query()->where('created_at', '>=', $startDate);
        if ($range === 'yesterday') {
            $campaignQuery->where('created_at', '<', Carbon::today());
        }

        $ownerIds = $user->accessibleOwnerIds();
        if ($ownerIds !== null) {
            $campaignQuery->whereIn('user_id', $ownerIds);
        }

        $stats = (clone $campaignQuery)->selectRaw('
            COALESCE(SUM(sent_count), 0) as total_sent,
            COALESCE(SUM(delivered_count), 0) as total_delivered,
            COALESCE(SUM(hard_bounce_count + soft_bounce_count), 0) as total_bounced,
            COALESCE(SUM(complaint_count), 0) as total_complaints,
            COALESCE(SUM(unique_open_count), 0) as total_opens,
            COALESCE(SUM(unique_click_count), 0) as total_clicks
        ')->first();

        $activeCampaigns = (clone $campaignQuery)->whereIn('status', ['queued', 'sending'])->count();
        $scheduledCampaigns = (clone $campaignQuery)->where('status', 'scheduled')->count();

        $recentCampaigns = (clone $campaignQuery)
            ->with('senderIdentity:id,display_name,email')
            ->latest()
            ->limit(5)
            ->get();

        $dailyVolume = (clone $campaignQuery)
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('SUM(sent_count) as sent'),
                DB::raw('SUM(delivered_count) as delivered'),
                DB::raw('SUM(hard_bounce_count + soft_bounce_count) as bounced')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $sesAccount = AwsSesAccount::where('is_default', true)->first();
        $alerts = DeliverabilityAlert::query()
            ->visibleTo($user)
            ->where('is_resolved', false)
            ->latest()
            ->limit(5)
            ->get();

        return response()->json([
            'summary' => [
                'total_sent' => (int) ($stats->total_sent ?? 0),
                'total_delivered' => (int) ($stats->total_delivered ?? 0),
                'total_bounced' => (int) ($stats->total_bounced ?? 0),
                'total_complaints' => (int) ($stats->total_complaints ?? 0),
                'total_opens' => (int) ($stats->total_opens ?? 0),
                'total_clicks' => (int) ($stats->total_clicks ?? 0),
                'active_campaigns' => $activeCampaigns,
                'scheduled_campaigns' => $scheduledCampaigns,
            ],
            'daily_volume' => $dailyVolume,
            'recent_campaigns' => $recentCampaigns,
            'ses_health' => $sesAccount ? [
                'name' => $sesAccount->name,
                'region' => $sesAccount->region,
                'sending_enabled' => $sesAccount->sending_enabled,
                'production_access' => $sesAccount->production_access,
                'daily_quota' => $sesAccount->daily_quota,
                'sent_last_24_hours' => $sesAccount->sent_last_24_hours,
                'max_send_rate' => $sesAccount->max_send_rate,
                'mock_mode' => (bool) config('ses.mock_mode', true),
            ] : null,
            'alerts' => $alerts,
        ]);
    }
}
