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
}
