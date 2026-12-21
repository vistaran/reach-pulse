<?php

namespace Tests\Feature;

use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignSendCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_send_marks_the_campaign_completed(): void
    {
        [$campaign, $recipient] = $this->queuedRecipient('sent@example.com');

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient->id);

        $recipient->refresh();
        $campaign->refresh();

        $this->assertSame('sent', $recipient->status);
        $this->assertSame('completed', $campaign->status);
        $this->assertNotNull($campaign->completed_at);
    }

    public function test_suppressed_recipient_is_skipped_and_campaign_completes(): void
    {
        [$campaign, $recipient] = $this->queuedRecipient('skip@example.com');

        Suppression::create([
            'email' => 'skip@example.com',
            'reason' => 'manual',
            'status' => 'active',
        ]);

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient->id);

        $recipient->refresh();
        $campaign->refresh();

        $this->assertSame('skipped', $recipient->status);
        $this->assertSame('completed', $campaign->status);
        $this->assertNotNull($campaign->completed_at);
        $this->assertSame(0, $campaign->sent_count);
    }

    public function test_missing_sender_fails_the_recipient_and_campaign_completes(): void
    {
        [$campaign, $recipient] = $this->queuedRecipient('missing-sender@example.com');

        $campaign->senderIdentity->delete();

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient->id);

        $recipient->refresh();
        $campaign->refresh();

        $this->assertSame('failed', $recipient->status);
        $this->assertSame('completed', $campaign->status);
        $this->assertNotNull($campaign->completed_at);
    }

    /**
     * @return array{0: Campaign, 1: CampaignRecipient}
     */
    private function queuedRecipient(string $email): array
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Ada',
            'email' => $email,
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Completion check',
            'subject' => 'Hello {{first_name}}',
            'html_content' => '<p>Hi {{first_name}}</p>',
            'status' => 'queued',
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => $email,
            'status' => 'queued',
        ]);

        return [$campaign, $recipient];
    }
}
