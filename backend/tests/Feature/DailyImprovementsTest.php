<?php

namespace Tests\Feature;

use App\Jobs\SendCampaignEmailJob;
use App\Models\Campaign;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Models\User;
use App\Services\Ses\SesService;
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

    public function test_suspended_user_token_cannot_use_protected_routes_but_can_logout(): void
    {
        $this->seed(DatabaseSeeder::class);

        $login = $this->postJson('/api/auth/login', [
            'email' => 'employee@vistaran.com',
            'password' => 'Employee@123456',
        ])->assertOk();

        $token = $login->json('token');
        $employee = User::where('email', 'employee@vistaran.com')->first();
        $employee->update(['status' => 'suspended']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Your account is currently suspended.');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/contacts')
            ->assertUnauthorized();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertOk();
    }

    public function test_completed_campaign_cannot_approve_or_send_remaining_ai_drafts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'late-draft@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Completed AI Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'completed',
            'uses_ai_personalization' => true,
        ]);
        $draft = CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'subject' => 'Follow up',
            'email_body' => '<p>Hello there.</p>',
            'status' => 'ready',
            'quality_review' => ['status' => 'approved', 'score' => 90],
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertStatus(422);

        $this->assertSame('ready', $draft->fresh()->status);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'late-draft@example.com',
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'late-draft@example.com',
            'status' => 'queued',
        ]);

        $this->mock(SesService::class, function ($mock) {
            $mock->shouldReceive('sendEmail')->never();
        });

        (new SendCampaignEmailJob($campaign->id, $recipient->id))->handle(
            app(SesService::class),
            app(\App\Services\TemplateRenderService::class),
            app(\App\Services\Tracking\ClickTracker::class)
        );

        $this->assertSame('queued', $recipient->fresh()->status);
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_delivery_webhook_does_not_overwrite_a_bounce(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'bounce-then-delivery@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Bounce Then Delivery',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'sending',
            'sent_count' => 1,
        ]);
        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'bounce-then-delivery@example.com',
            'ses_message_id' => 'ses-msg-bounce-delivery',
            'status' => 'sent',
        ]);

        $this->postJson('/api/webhooks/ses', [
            'eventType' => 'Bounce',
            'mail' => ['messageId' => 'ses-msg-bounce-delivery'],
            'bounce' => [
                'bounceType' => 'Permanent',
                'bouncedRecipients' => [
                    ['emailAddress' => 'bounce-then-delivery@example.com', 'diagnosticCode' => '550 5.1.1 User Unknown'],
                ],
            ],
        ])->assertOk();

        $this->postJson('/api/webhooks/ses', [
            'eventType' => 'Delivery',
            'mail' => ['messageId' => 'ses-msg-bounce-delivery'],
        ])->assertOk();

        $this->assertSame('bounced', $recipient->fresh()->status);
        $this->assertSame(0, (int) $campaign->fresh()->delivered_count);
        $this->assertSame(1, (int) $campaign->fresh()->hard_bounce_count);
    }
}
