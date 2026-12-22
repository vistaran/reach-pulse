<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SesWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_hard_bounce_webhook_suppresses_contact_and_updates_campaign_metrics(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'bounced@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Bounce Test',
            'subject' => 'Hello',
            'html_content' => '<p>Test</p>',
            'status' => 'sending',
            'sent_count' => 1,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'bounced@example.com',
            'ses_message_id' => 'ses-msg-123',
            'status' => 'sent',
        ]);

        $this->postJson('/api/webhooks/ses', [
            'eventType' => 'Bounce',
            'mail' => ['messageId' => 'ses-msg-123'],
            'bounce' => [
                'bounceType' => 'Permanent',
                'bouncedRecipients' => [
                    ['emailAddress' => 'bounced@example.com', 'diagnosticCode' => '550 5.1.1 User Unknown'],
                ],
            ],
        ])->assertOk()->assertJson(['status' => 'processed']);

        $this->assertDatabaseHas('suppressions', [
            'email' => 'bounced@example.com',
            'reason' => 'hard_bounce',
            'status' => 'active',
        ]);
        $this->assertEquals('bounced', $contact->fresh()->status);
        $this->assertEquals('bounced', $recipient->fresh()->status);
        $this->assertEquals(1, $campaign->fresh()->hard_bounce_count);
    }

    public function test_duplicate_reject_webhook_counts_the_recipient_once(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'rejected@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Reject Test',
            'subject' => 'Hello',
            'html_content' => '<p>Test</p>',
            'status' => 'sending',
            'sent_count' => 1,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'rejected@example.com',
            'ses_message_id' => 'ses-msg-reject',
            'status' => 'sent',
        ]);

        $payload = [
            'eventType' => 'Reject',
            'mail' => ['messageId' => 'ses-msg-reject'],
            'reject' => ['reason' => 'Bad content'],
        ];

        $this->postJson('/api/webhooks/ses', $payload)->assertOk()->assertJson(['status' => 'processed']);
        $this->postJson('/api/webhooks/ses', $payload)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertEquals('rejected', $recipient->fresh()->status);
        $this->assertEquals('Bad content', $recipient->fresh()->bounce_reason);
        $this->assertEquals(1, $campaign->fresh()->reject_count);
        $this->assertEquals(1, CampaignEvent::where('event_type', 'reject')->count());
    }

    public function test_replayed_open_and_click_webhooks_count_once_per_event_timestamp(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'engaged@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Engagement Test',
            'subject' => 'Hello',
            'html_content' => '<p>Test</p>',
            'status' => 'sending',
            'sent_count' => 1,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'engaged@example.com',
            'ses_message_id' => 'ses-msg-engage',
            'status' => 'delivered',
        ]);

        $open = [
            'eventType' => 'Open',
            'mail' => ['messageId' => 'ses-msg-engage'],
            'open' => [
                'timestamp' => '2026-12-22T01:15:00.000Z',
                'ipAddress' => '203.0.113.10',
                'userAgent' => 'Mozilla/5.0',
            ],
        ];
        $laterOpen = $open;
        $laterOpen['open']['timestamp'] = '2026-12-22T01:20:00.000Z';

        $click = [
            'eventType' => 'Click',
            'mail' => ['messageId' => 'ses-msg-engage'],
            'click' => [
                'timestamp' => '2026-12-22T01:16:00.000Z',
                'ipAddress' => '203.0.113.10',
                'userAgent' => 'Mozilla/5.0',
                'link' => 'https://example.com/offer',
            ],
        ];

        $this->postJson('/api/webhooks/ses', $open)->assertOk();
        $this->postJson('/api/webhooks/ses', $open)->assertOk();
        $this->postJson('/api/webhooks/ses', $laterOpen)->assertOk();
        $this->postJson('/api/webhooks/ses', $click)->assertOk();
        $this->postJson('/api/webhooks/ses', $click)->assertOk();

        $campaign->refresh();
        $recipient->refresh();

        $this->assertEquals(2, $campaign->open_count);
        $this->assertEquals(1, $campaign->unique_open_count);
        $this->assertEquals(2, $recipient->open_count);
        $this->assertEquals(1, $campaign->click_count);
        $this->assertEquals(1, $campaign->unique_click_count);
        $this->assertEquals(1, $recipient->click_count);
        $this->assertEquals(2, CampaignEvent::where('event_type', 'open')->count());
        $this->assertEquals(1, CampaignEvent::where('event_type', 'click')->count());
        $this->assertDatabaseHas('campaign_events', [
            'event_type' => 'open',
            'ip_address' => '203.0.113.10',
            'user_agent' => 'Mozilla/5.0',
        ]);
        $this->assertDatabaseHas('campaign_events', [
            'event_type' => 'click',
            'url' => 'https://example.com/offer',
        ]);
    }
}
