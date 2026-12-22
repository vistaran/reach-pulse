<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use App\Models\UnsubscribeRequest;
use App\Services\Tracking\ClickTracker;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PublicTrackingController extends Controller
{
    public function trackOpen(Request $request, string $token): Response
    {
        $recipient = CampaignRecipient::with('campaign')->where('tracking_token', $token)->first();

        if ($recipient) {
            $isFirstOpen = is_null($recipient->opened_at);
            $recipient->increment('open_count');
            if ($isFirstOpen) {
                $recipient->update(['opened_at' => now()]);
                $recipient->campaign?->increment('unique_open_count');
            }
            $recipient->campaign?->increment('open_count');

            CampaignEvent::create([
                'campaign_id' => $recipient->campaign_id,
                'campaign_recipient_id' => $recipient->id,
                'event_type' => 'open',
                'user_agent' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'occurred_at' => now(),
            ]);
        }

        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        return response($gif, 200)->header('Content-Type', 'image/gif');
    }

    public function unsubscribe(Request $request, string $token)
    {
        $recipient = CampaignRecipient::with(['campaign', 'contact'])->where('tracking_token', $token)->first();

        if (!$recipient) {
            return response()->json(['message' => 'Invalid unsubscribe token.'], 404);
        }

        if ($request->isMethod('get') && !$recipient->unsubscribed_at) {
            $action = e('/api/public/unsubscribe/' . $token);

            return response(
                '<html><body style="font-family:sans-serif;text-align:center;padding:48px;">'
                . '<h2>Confirm unsubscribe</h2>'
                . '<p>Click the button below to stop marketing emails from us.</p>'
                . '<form method="post" action="' . $action . '">'
                . '<button type="submit" style="padding:10px 18px;font-size:16px;">Unsubscribe</button>'
                . '</form></body></html>',
                200
            )->header('Content-Type', 'text/html');
        }

        if (!$recipient->unsubscribed_at) {
            $email = strtolower(trim((string) $recipient->email));
            $recipient->update(['unsubscribed_at' => now()]);
            $recipient->campaign?->increment('unsubscribe_count');
            $recipient->contact?->update([
                'status' => 'unsubscribed',
                'consent_status' => 'opted_out',
            ]);

            Suppression::updateOrCreate(
                ['email' => $email],
                [
                    'reason' => 'unsubscribe',
                    'source_campaign_id' => $recipient->campaign_id,
                    'event_details' => 'Recipient unsubscribed via link',
                    'status' => 'active',
                    'suppressed_at' => now(),
                ]
            );

            UnsubscribeRequest::create([
                'contact_id' => $recipient->contact_id,
                'campaign_id' => $recipient->campaign_id,
                'email' => $email,
                'method' => $request->isMethod('post') ? 'one_click_rfc8058' : 'link',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        if ($request->isMethod('post')) {
            return response()->json(['message' => 'Unsubscribed successfully.']);
        }

        return response('<html><body style="font-family:sans-serif;text-align:center;padding:48px;"><h2>You have been unsubscribed</h2><p>You will no longer receive marketing emails from us.</p></body></html>', 200)
            ->header('Content-Type', 'text/html');
    }

    public function trackClick(Request $request, string $token, ClickTracker $clicks)
    {
        $url = $clicks->verify(
            $token,
            (string) $request->query('u', ''),
            (string) $request->query('s', '')
        );

        if ($url === null) {
            return response('Invalid tracking link.', 403);
        }

        $recipient = CampaignRecipient::with('campaign')->where('tracking_token', $token)->first();
        if ($recipient) {
            $recipient->increment('click_count');
            if (is_null($recipient->clicked_at)) {
                $recipient->update(['clicked_at' => now()]);
                $recipient->campaign?->increment('unique_click_count');
            }
            $recipient->campaign?->increment('click_count');

            CampaignEvent::create([
                'campaign_id' => $recipient->campaign_id,
                'campaign_recipient_id' => $recipient->id,
                'event_type' => 'click',
                'url' => $url,
                'user_agent' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'occurred_at' => now(),
            ]);
        }

        return redirect()->away($url);
    }
}
