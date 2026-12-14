<?php

namespace App\Services\Campaign;

class TrackingSummary
{
    /**
     * Counts and rates for one campaign or an aggregate row.
     *
     * @return array<string, int|float>
     */
    public static function from(object $row): array
    {
        $sent = (int) ($row->sent_count ?? $row->sent ?? 0);
        $delivered = (int) ($row->delivered_count ?? $row->delivered ?? 0);
        $bounced = (int) (($row->hard_bounce_count ?? 0) + ($row->soft_bounce_count ?? 0));
        if (!isset($row->hard_bounce_count) && isset($row->bounced)) {
            $bounced = (int) $row->bounced;
        }
        $complaints = (int) ($row->complaint_count ?? $row->complaints ?? 0);
        $uniqueOpens = (int) ($row->unique_open_count ?? $row->unique_opens ?? 0);
        $opens = (int) ($row->open_count ?? $row->opens ?? 0);
        $uniqueClicks = (int) ($row->unique_click_count ?? $row->unique_clicks ?? 0);
        $clicks = (int) ($row->click_count ?? $row->clicks ?? 0);
        $unsubscribes = (int) ($row->unsubscribe_count ?? $row->unsubscribes ?? 0);
        $recipients = (int) ($row->total_recipients ?? $row->recipients ?? 0);
        $campaigns = (int) ($row->campaigns ?? 0);

        $sentBase = max(1, $sent);
        $deliveredBase = max(1, $delivered ?: $sent);

        return [
            'campaigns' => $campaigns,
            'recipients' => $recipients,
            'sent' => $sent,
            'delivered' => $delivered,
            'bounced' => $bounced,
            'complaints' => $complaints,
            'unique_opens' => $uniqueOpens,
            'opens' => $opens,
            'unique_clicks' => $uniqueClicks,
            'clicks' => $clicks,
            'unsubscribes' => $unsubscribes,
            'delivery_rate' => $sent === 0 ? 0 : round(($delivered / $sentBase) * 100, 2),
            'bounce_rate' => $sent === 0 ? 0 : round(($bounced / $sentBase) * 100, 2),
            'complaint_rate' => $sent === 0 ? 0 : round(($complaints / $sentBase) * 100, 3),
            'open_rate' => $sent === 0 ? 0 : round(($uniqueOpens / $deliveredBase) * 100, 2),
            'click_rate' => $sent === 0 ? 0 : round(($uniqueClicks / $deliveredBase) * 100, 2),
            'unsubscribe_rate' => $sent === 0 ? 0 : round(($unsubscribes / $sentBase) * 100, 2),
        ];
    }
}
