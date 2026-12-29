<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\EmailTemplate;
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

    public function test_contact_update_rejects_mixed_case_duplicate_emails(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $existing = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'taken.person@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'editable.person@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/contacts/{$contact->id}", [
                'email' => 'Taken.Person@Example.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame('editable.person@example.com', $contact->fresh()->email);
        $this->assertSame(1, Contact::whereRaw('LOWER(email) = ?', ['taken.person@example.com'])->count());
        $this->assertSame($existing->id, Contact::where('email', 'taken.person@example.com')->first()->id);
    }

    public function test_agent_api_finds_owners_and_contacts_regardless_of_email_case(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner = User::where('email', 'employee@vistaran.com')->first();
        $owner->update(['email' => 'Employee@Vistaran.com']);

        $group = ContactGroup::create([
            'owner_id' => $owner->id,
            'name' => 'Case List',
        ]);
        $contact = Contact::create([
            'owner_id' => $owner->id,
            'email' => 'Casey.Jones@Example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->getJson('/api/agent/contacts?owner_email=employee@vistaran.com&search=casey')
            ->assertOk()
            ->assertJsonPath('data.0.email', 'Casey.Jones@Example.com');

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson('/api/agent/contacts', [
                'owner_email' => 'EMPLOYEE@VISTARAN.COM',
                'email' => 'casey.jones@example.com',
                'first_name' => 'Casey',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(1, Contact::whereRaw('LOWER(email) = ?', ['casey.jones@example.com'])->count());

        $this->withHeader('X-Api-Key', 'test-agent-key')
            ->postJson("/api/agent/groups/{$group->id}/contacts", [
                'emails' => ['casey.jones@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('added.0.email', 'Casey.Jones@Example.com');

        $this->assertTrue($contact->groups()->where('contact_groups.id', $group->id)->exists());
    }

    public function test_template_and_campaign_html_is_sanitized_on_save(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $unsafeHtml = '<table width="100%"><tr><td><p onclick="alert(1)">Hi {{first_name}}</p><script>alert(1)</script><p><a href="https://vistaran.com">Safe</a></p><p><a href="javascript:alert(1)">Bad</a></p></td></tr></table>';

        $created = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/templates', [
                'name' => 'Sanitized Template',
                'subject' => 'Hello',
                'html_content' => $unsafeHtml,
            ])
            ->assertCreated();

        $templateHtml = $created->json('data.html_content');
        $this->assertStringContainsString('<table', $templateHtml);
        $this->assertStringContainsString('Hi {{first_name}}', $templateHtml);
        $this->assertStringContainsString('https://vistaran.com', $templateHtml);
        $this->assertStringNotContainsString('<script', $templateHtml);
        $this->assertStringNotContainsString('onclick', $templateHtml);
        $this->assertStringNotContainsString('javascript:', $templateHtml);

        $template = EmailTemplate::find($created->json('data.id'));
        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/templates/{$template->id}", [
                'html_content' => $unsafeHtml . '<iframe src="https://evil.test"></iframe>',
            ])
            ->assertOk();

        $updatedHtml = $template->fresh()->html_content;
        $this->assertStringNotContainsString('<script', $updatedHtml);
        $this->assertStringNotContainsString('<iframe', $updatedHtml);
        $this->assertStringContainsString('<table', $updatedHtml);

        $campaign = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/campaigns', [
                'name' => 'Sanitized Campaign',
                'sender_identity_id' => $sender->id,
                'subject' => 'Hello',
                'html_content' => $unsafeHtml,
            ])
            ->assertCreated();

        $campaignHtml = $campaign->json('data.html_content');
        $this->assertStringContainsString('<table', $campaignHtml);
        $this->assertStringContainsString('Hi {{first_name}}', $campaignHtml);
        $this->assertStringNotContainsString('<script', $campaignHtml);
        $this->assertStringNotContainsString('onclick', $campaignHtml);
        $this->assertStringNotContainsString('javascript:', $campaignHtml);
        $this->assertSame($campaignHtml, Campaign::find($campaign->json('data.id'))->html_content);
    }
}
