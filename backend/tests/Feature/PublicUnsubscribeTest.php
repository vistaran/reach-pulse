<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_unsubscribe_asks_for_confirmation_without_unsubscribing(): void
    {
        [$recipient, $contact] = $this->makeRecipient();

        $this->get('/api/public/unsubscribe/' . $recipient->tracking_token)
            ->assertOk()
            ->assertSee('Confirm unsubscribe', false)
            ->assertSee('method="post"', false);

        $this->assertNull($recipient->fresh()->unsubscribed_at);
        $this->assertSame('active', $contact->fresh()->status);
        $this->assertSame(0, $recipient->campaign->fresh()->unsubscribe_count);
        $this->assertDatabaseMissing('suppressions', ['email' => $contact->email]);
    }

    public function test_post_unsubscribe_is_idempotent(): void
    {
        [$recipient, $contact] = $this->makeRecipient();

        $this->postJson('/api/public/unsubscribe/' . $recipient->tracking_token)
            ->assertOk()
            ->assertJsonPath('message', 'Unsubscribed successfully.');

        $this->postJson('/api/public/unsubscribe/' . $recipient->tracking_token)
            ->assertOk();

        $this->assertNotNull($recipient->fresh()->unsubscribed_at);
        $this->assertSame('unsubscribed', $contact->fresh()->status);
        $this->assertSame(1, $recipient->campaign->fresh()->unsubscribe_count);
        $this->assertDatabaseHas('suppressions', [
            'email' => $contact->email,
            'reason' => 'unsubscribe',
            'status' => 'active',
        ]);
    }

    /**
     * @return array{0: CampaignRecipient, 1: Contact}
     */
    private function makeRecipient(): array
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'reader@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Unsubscribe Test',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'completed',
            'unsubscribe_count' => 0,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => $contact->email,
            'tracking_token' => 'unsub-token-1234567890',
            'status' => 'sent',
        ]);

        return [$recipient, $contact];
    }
}
