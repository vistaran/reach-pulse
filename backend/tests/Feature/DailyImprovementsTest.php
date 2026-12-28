<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\DeliverabilityAlert;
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

    public function test_sender_create_rejects_mixed_case_duplicate_emails(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@vistaran.com')->first();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'Outreach Duplicate',
                'email' => 'Outreach@Vistaran.com',
                'reply_to_email' => 'Reply@Vistaran.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(1, SenderIdentity::whereRaw('LOWER(email) = ?', ['outreach@vistaran.com'])->count());

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'News Desk',
                'email' => 'News@Vistaran.com',
                'reply_to_email' => 'News-Reply@Vistaran.com',
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'news@vistaran.com')
            ->assertJsonPath('data.reply_to_email', 'news-reply@vistaran.com');
    }

    public function test_manager_sender_create_assigns_the_creator_and_rejects_users_outside_the_team(): void
    {
        $this->seed(DatabaseSeeder::class);

        $manager = User::where('email', 'manager@vistaran.com')->first();
        $admin = User::where('email', 'admin@vistaran.com')->first();
        $employee = User::where('email', 'employee@vistaran.com')->first();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'Team Sender',
                'email' => 'team-sender@vistaran.com',
                'user_ids' => [$admin->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_ids']);

        $this->assertDatabaseMissing('sender_identities', [
            'email' => 'team-sender@vistaran.com',
        ]);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'Team Sender',
                'email' => 'team-sender@vistaran.com',
            ])
            ->assertCreated();

        $senderId = $created->json('data.id');
        $this->assertTrue($manager->senderIdentities()->where('sender_identities.id', $senderId)->exists());

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'Employee Sender',
                'email' => 'employee-sender@vistaran.com',
                'user_ids' => [$employee->id],
            ])
            ->assertCreated();

        $assigned = SenderIdentity::where('email', 'employee-sender@vistaran.com')->first();
        $this->assertTrue($employee->senderIdentities()->where('sender_identities.id', $assigned->id)->exists());
    }

    public function test_users_only_see_and_resolve_deliverability_alerts_for_campaigns_in_scope(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $admin = User::where('email', 'admin@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $ownCampaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Own Alert Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'paused',
        ]);
        $otherCampaign = Campaign::create([
            'user_id' => $other->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Other Alert Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'paused',
        ]);

        $ownAlert = DeliverabilityAlert::create([
            'campaign_id' => $ownCampaign->id,
            'sender_identity_id' => $sender->id,
            'severity' => 'warning',
            'type' => 'complaint_received',
            'title' => "Spam complaint on 'Own Alert Campaign'",
            'message' => 'Recipient own@example.com filed a complaint.',
        ]);
        $otherAlert = DeliverabilityAlert::create([
            'campaign_id' => $otherCampaign->id,
            'sender_identity_id' => $sender->id,
            'severity' => 'warning',
            'type' => 'complaint_received',
            'title' => "Spam complaint on 'Other Alert Campaign'",
            'message' => 'Recipient other@example.com filed a complaint.',
        ]);
        $orgAlert = DeliverabilityAlert::create([
            'severity' => 'info',
            'type' => 'quota_warning',
            'title' => 'SES quota warning',
            'message' => 'Daily quota is nearly exhausted.',
        ]);

        $employeeDashboard = $this->actingAs($employee, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertOk()
            ->json('alerts');
        $employeeAlertIds = collect($employeeDashboard)->pluck('id')->all();
        $this->assertContains($ownAlert->id, $employeeAlertIds);
        $this->assertContains($orgAlert->id, $employeeAlertIds);
        $this->assertNotContains($otherAlert->id, $employeeAlertIds);

        $employeeDeliverability = $this->actingAs($employee, 'sanctum')
            ->getJson('/api/deliverability/domains')
            ->assertOk()
            ->json('alerts');
        $employeeDeliverabilityIds = collect($employeeDeliverability)->pluck('id')->all();
        $this->assertContains($ownAlert->id, $employeeDeliverabilityIds);
        $this->assertNotContains($otherAlert->id, $employeeDeliverabilityIds);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/deliverability/alerts/{$otherAlert->id}/resolve")
            ->assertForbidden();
        $this->assertFalse($otherAlert->fresh()->is_resolved);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/deliverability/alerts/{$ownAlert->id}/resolve")
            ->assertOk();
        $this->assertTrue($ownAlert->fresh()->is_resolved);

        $adminAlertIds = collect(
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/deliverability/domains')
                ->assertOk()
                ->json('alerts')
        )->pluck('id')->all();
        $this->assertContains($otherAlert->id, $adminAlertIds);
        $this->assertContains($orgAlert->id, $adminAlertIds);
    }
}
