<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignAndSuppressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_suppressed_contacts_are_excluded_and_campaign_launches_in_mock_mode(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $activeContact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Alice',
            'email' => 'alice@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $suppressedContact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Bob',
            'email' => 'bob@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        Suppression::create([
            'email' => 'bob@example.com',
            'reason' => 'hard_bounce',
            'status' => 'active',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Test Outreach',
            'subject' => 'Hello {{first_name}}',
            'html_content' => '<p>Hi {{first_name}}</p>',
            'status' => 'draft',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $campaign->refresh();
        $this->assertEquals(1, $campaign->total_recipients);
        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'alice@example.com',
        ]);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'bob@example.com',
        ]);
    }
}
