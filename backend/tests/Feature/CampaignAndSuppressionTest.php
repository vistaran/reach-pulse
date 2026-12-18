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

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/campaigns')
            ->assertOk()
            ->assertJsonPath('summary.sent', 1)
            ->assertJsonPath('summary.delivery_rate', 0);

        $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/analytics")
            ->assertOk()
            ->assertJsonPath('summary.sent', 1)
            ->assertJsonPath('summary.unique_opens', 0)
            ->assertJsonStructure([
                'summary' => ['open_rate', 'click_rate', 'bounce_rate', 'unsubscribe_rate'],
            ]);
    }

    public function test_employee_cannot_launch_or_read_another_users_campaign(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'sales@vistaran.com')->first();

        Contact::create([
            'owner_id' => $other->id,
            'email' => 'charlie@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $other->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Other Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}")
            ->assertForbidden();

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertForbidden();

        $manager = User::where('email', 'manager@vistaran.com')->first();
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}")
            ->assertOk();
    }

    public function test_launch_does_not_include_contacts_owned_by_someone_else(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'mine@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        Contact::create([
            'owner_id' => $other->id,
            'email' => 'theirs@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Scoped Outreach',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'mine@example.com',
        ]);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'theirs@example.com',
        ]);
    }

    public function test_suppression_list_is_searchable_and_paginated(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@vistaran.com')->first();

        Suppression::create([
            'email' => 'find-me@example.com',
            'reason' => 'manual',
            'status' => 'active',
        ]);

        for ($i = 0; $i < 25; $i++) {
            Suppression::create([
                'email' => "bulk{$i}@example.com",
                'reason' => 'manual',
                'status' => 'active',
            ]);
        }

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/suppressions?page=2')
            ->assertOk()
            ->assertJsonPath('per_page', 25)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 26)
            ->assertJsonCount(1, 'data');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/suppressions?search=find-me')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.email', 'find-me@example.com');
    }
}
