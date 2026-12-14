<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Services\Campaign\TrackingSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentTrackingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string'],
            'campaign_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Campaign::query()->with('senderIdentity:id,display_name,email');

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['campaign_id'])) {
            $query->whereKey($validated['campaign_id']);
        }

        $totals = (clone $query)
            ->setEagerLoads([])
            ->reorder()
            ->selectRaw('
                COUNT(*) as campaigns,
                COALESCE(SUM(total_recipients), 0) as recipients,
                COALESCE(SUM(sent_count), 0) as sent,
                COALESCE(SUM(delivered_count), 0) as delivered,
                COALESCE(SUM(hard_bounce_count + soft_bounce_count), 0) as bounced,
                COALESCE(SUM(complaint_count), 0) as complaints,
                COALESCE(SUM(unique_open_count), 0) as unique_opens,
                COALESCE(SUM(open_count), 0) as opens,
                COALESCE(SUM(unique_click_count), 0) as unique_clicks,
                COALESCE(SUM(click_count), 0) as clicks,
                COALESCE(SUM(unsubscribe_count), 0) as unsubscribes
            ')
            ->first();

        $limit = (int) ($validated['limit'] ?? 50);
        $campaigns = $query->latest()->limit($limit)->get();
        $statusCounts = $this->recipientStatusCounts($campaigns->pluck('id')->all());

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'kpi' => TrackingSummary::from($totals),
            'campaigns' => $campaigns->map(function (Campaign $campaign) use ($statusCounts) {
                $summary = TrackingSummary::from($campaign);
                $summary['recipients'] = (int) $campaign->total_recipients;

                return [
                    'id' => $campaign->id,
                    'name' => $campaign->name,
                    'status' => $campaign->status,
                    'type' => $campaign->type,
                    'subject' => $campaign->subject,
                    'sender' => $campaign->senderIdentity?->email,
                    'pause_reason' => $campaign->pause_reason,
                    'scheduled_at' => $campaign->scheduled_at,
                    'started_at' => $campaign->started_at,
                    'completed_at' => $campaign->completed_at,
                    'updated_at' => $campaign->updated_at,
                    'tracking' => $summary,
                    'recipients_by_status' => $statusCounts[$campaign->id] ?? [],
                ];
            })->values(),
        ]);
    }

    /**
     * @param  array<int>  $campaignIds
     * @return array<int, array<string, int>>
     */
    private function recipientStatusCounts(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $rows = CampaignRecipient::query()
            ->selectRaw('campaign_id, status, COUNT(*) as total')
            ->whereIn('campaign_id', $campaignIds)
            ->groupBy('campaign_id', 'status')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->campaign_id][(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }
}
