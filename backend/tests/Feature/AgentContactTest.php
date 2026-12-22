<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Suppression;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_can_add_search_and_group_contacts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::where('email', 'vandanaba@vistaran.com')->first();
        $group = ContactGroup::create([
            'owner_id' => $owner->id,
            'name' => 'Agent List',
        ]);

        Suppression::create([
            'email' => 'blocked@example.com',
            'reason' => 'unsubscribe',
            'status' => 'active',
        ]);

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson('/api/agent/contacts', [
                'owner_email' => 'vandanaba@vistaran.com',
                'group_id' => $group->id,
                'email' => 'ada@example.com',
                'first_name' => 'Ada',
                'company' => 'Analytical Engines',
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.groups.0.id', $group->id);

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson('/api/agent/contacts', [
                'owner_email' => 'vandanaba@vistaran.com',
                'email' => 'blocked@example.com',
            ])
            ->assertStatus(422);

        $bulk = $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson('/api/agent/contacts/bulk', [
                'owner_email' => 'vandanaba@vistaran.com',
                'group_id' => $group->id,
                'contacts' => [
                    ['email' => 'ada@example.com', 'first_name' => 'Ada'],
                    ['email' => 'grace@example.com', 'first_name' => 'Grace', 'company' => 'Navy'],
                    ['email' => 'not-an-email'],
                    ['email' => 'blocked@example.com'],
                ],
            ]);

        $bulk->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('duplicates', 1)
            ->assertJsonPath('invalid_emails', 1)
            ->assertJsonPath('suppressed', 1);

        $this->assertTrue(
            Contact::where('email', 'grace@example.com')->first()->groups()->where('contact_groups.id', $group->id)->exists()
        );

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->getJson('/api/agent/contacts?search=grace&owner_email=vandanaba@vistaran.com')
            ->assertOk()
            ->assertJsonPath('data.0.email', 'grace@example.com')
            ->assertJsonPath('data.0.company', 'Navy');

        $extra = Contact::create([
            'owner_id' => $owner->id,
            'email' => 'alan@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        Contact::create([
            'owner_id' => $owner->id,
            'email' => 'blocked@example.com',
            'status' => 'unsubscribed',
            'consent_status' => 'opted_out',
        ]);

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson("/api/agent/groups/{$group->id}/contacts", [
                'emails' => ['alan@example.com', 'blocked@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('added.0.email', 'alan@example.com')
            ->assertJsonPath('skipped.0.email', 'blocked@example.com');

        $this->assertTrue($extra->groups()->where('contact_groups.id', $group->id)->exists());
    }

    public function test_agent_cannot_add_another_owners_contact_to_a_group(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner = User::where('email', 'vandanaba@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $group = ContactGroup::create([
            'owner_id' => $owner->id,
            'name' => 'Owner List',
        ]);
        $foreign = Contact::create([
            'owner_id' => $other->id,
            'email' => 'foreign@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson("/api/agent/groups/{$group->id}/contacts", [
                'contact_ids' => [$foreign->id],
                'emails' => ['foreign@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('added', [])
            ->assertJsonPath('skipped.0.email', 'foreign@example.com')
            ->assertJsonPath('skipped.0.reason', 'owner_mismatch');

        $this->assertFalse($foreign->groups()->where('contact_groups.id', $group->id)->exists());
    }
}
