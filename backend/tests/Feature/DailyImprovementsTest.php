<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_accepts_email_regardless_of_case(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->postJson('/api/auth/login', [
            'email' => 'Employee@Vistaran.com',
            'password' => 'Employee@123456',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', 'employee@vistaran.com');
    }

    public function test_unsubscribe_stores_a_lowercase_suppression_email(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'Pat.Lee@Example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Unsubscribe Case Test',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'sending',
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'Pat.Lee@Example.com',
            'status' => 'sent',
        ]);

        $this->postJson("/api/public/unsubscribe/{$recipient->tracking_token}")
            ->assertOk()
            ->assertJson(['message' => 'Unsubscribed successfully.']);

        $this->assertDatabaseHas('suppressions', [
            'email' => 'pat.lee@example.com',
            'reason' => 'unsubscribe',
            'status' => 'active',
        ]);
        $this->assertTrue(Suppression::isSuppressed('Pat.Lee@Example.com'));
        $this->assertSame('unsubscribed', $contact->fresh()->status);
    }

    public function test_employee_cannot_remove_another_owners_contact_from_a_group(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();

        $group = ContactGroup::create([
            'owner_id' => $employee->id,
            'name' => 'My List',
        ]);

        $ownContact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'mine@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $theirContact = Contact::create([
            'owner_id' => $other->id,
            'email' => 'theirs@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $group->contacts()->sync([$ownContact->id, $theirContact->id]);

        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/groups/{$group->id}/contacts/{$theirContact->id}")
            ->assertForbidden();

        $this->assertTrue($group->contacts()->where('contacts.id', $theirContact->id)->exists());

        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/groups/{$group->id}/contacts/{$ownContact->id}")
            ->assertOk();

        $this->assertFalse($group->contacts()->where('contacts.id', $ownContact->id)->exists());
    }

    public function test_employee_can_restore_their_own_soft_deleted_contact(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'restore-me@example.com',
            'first_name' => 'Old',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact->delete();

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/contacts', [
                'email' => 'restore-me@example.com',
                'first_name' => 'New',
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'restore-me@example.com')
            ->assertJsonPath('data.first_name', 'New')
            ->assertJsonPath('data.owner_id', $employee->id);

        $this->assertSame(1, Contact::where('email', 'restore-me@example.com')->count());
        $this->assertNull(Contact::where('email', 'restore-me@example.com')->first()->deleted_at);
    }

    public function test_employee_cannot_restore_another_owners_soft_deleted_contact(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $other->id,
            'email' => 'taken@example.com',
            'first_name' => 'Taken',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact->delete();

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/contacts', [
                'email' => 'taken@example.com',
                'first_name' => 'Hijack',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $trashed = Contact::onlyTrashed()->where('email', 'taken@example.com')->first();
        $this->assertNotNull($trashed);
        $this->assertSame($other->id, $trashed->owner_id);
        $this->assertSame('Taken', $trashed->first_name);
    }

    public function test_manager_csv_restore_keeps_the_original_contact_owner(): void
    {
        $this->seed(DatabaseSeeder::class);

        $manager = User::where('email', 'manager@vistaran.com')->first();
        $employee = User::where('email', 'employee@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'team-restore@example.com',
            'first_name' => 'Old',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact->delete();

        $csv = \Illuminate\Http\UploadedFile::fake()->createWithContent(
            'contacts.csv',
            "email,first_name\nteam-restore@example.com,New\n"
        );

        $this->actingAs($manager, 'sanctum')
            ->post('/api/contacts/import-csv', ['file' => $csv], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('report.imported', 1);

        $this->assertDatabaseHas('contacts', [
            'email' => 'team-restore@example.com',
            'first_name' => 'New',
            'owner_id' => $employee->id,
            'deleted_at' => null,
        ]);
    }

    public function test_agent_cannot_restore_another_owners_soft_deleted_contact(): void
    {
        $this->seed(DatabaseSeeder::class);

        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $other->id,
            'email' => 'agent-taken@example.com',
            'first_name' => 'Taken',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact->delete();

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson('/api/agent/contacts', [
                'owner_email' => 'employee@vistaran.com',
                'email' => 'agent-taken@example.com',
                'first_name' => 'Hijack',
            ])
            ->assertStatus(422);

        $trashed = Contact::onlyTrashed()->where('email', 'agent-taken@example.com')->first();
        $this->assertNotNull($trashed);
        $this->assertSame($other->id, $trashed->owner_id);
    }
}
