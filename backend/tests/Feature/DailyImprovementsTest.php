<?php

namespace Tests\Feature;

use App\Jobs\SendCampaignEmailJob;
use App\Models\AiGenerationJob;
use App\Models\Campaign;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\DeliverabilityAlert;
use App\Models\EmailTemplate;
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

    public function test_paused_ai_campaign_can_resume_queued_recipients(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Ada',
            'email' => 'resume-ai@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Paused AI Outreach',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'paused',
            'pause_reason' => 'Paused by user',
            'uses_ai_personalization' => true,
            'total_recipients' => 1,
        ]);

        $draft = CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'subject' => 'Freight timing',
            'email_body' => '<p>Hi Ada,</p><p>Your freight services caught my eye.</p>',
            'status' => 'queued',
            'quality_review' => ['status' => 'approved', 'score' => 90],
        ]);

        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'resume-ai@example.com',
            'subject_override' => $draft->subject,
            'html_override' => $draft->email_body,
            'ai_draft_id' => $draft->id,
            'status' => 'queued',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $campaign->refresh();
        $this->assertContains($campaign->status, ['queued', 'sending', 'completed']);
        $this->assertNull($campaign->pause_reason);
        $this->assertSame('sent', CampaignRecipient::where('campaign_id', $campaign->id)->value('status'));
        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_cancelled_campaign_cannot_retry_or_regenerate_ai_drafts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Ada',
            'email' => 'cancelled-ai@example.com',
            'company' => 'Example Logistics',
            'website' => 'https://1.1.1.1',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Cancelled AI Outreach',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'cancelled',
            'uses_ai_personalization' => true,
        ]);

        $job = AiGenerationJob::create([
            'campaign_id' => $campaign->id,
            'created_by' => $employee->id,
            'status' => 'completed',
            'total_contacts' => 1,
            'total_failed' => 1,
        ]);

        $draft = CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'generation_job_id' => $job->id,
            'research_key' => 'domain:1.1.1.1',
            'subject' => 'Freight timing',
            'email_body' => '<p>Hi Ada,</p><p>Draft body.</p>',
            'status' => 'generation_failed',
            'error_message' => 'Writer failed.',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/ai-generation/retry-failed")
            ->assertStatus(422);

        $this->assertSame('generation_failed', $draft->fresh()->status);
        $this->assertSame('completed', $job->fresh()->status);

        $draft->update(['status' => 'ready']);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/regenerate", [
                'feedback' => 'Make this shorter.',
            ])
            ->assertStatus(422);

        $this->assertSame('ready', $draft->fresh()->status);
    }

    public function test_contact_create_rejects_email_duplicates_regardless_of_case(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'casey@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/contacts', [
                'email' => 'Casey@Example.com',
                'first_name' => 'Casey',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertEquals(1, Contact::whereRaw('LOWER(email) = ?', ['casey@example.com'])->count());
    }

    public function test_employee_cannot_attach_another_users_draft_template_to_a_campaign(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $foreignDraft = EmailTemplate::create([
            'owner_id' => $other->id,
            'name' => 'Private Draft',
            'subject' => 'Secret',
            'html_content' => '<p>Secret draft</p>',
            'is_draft' => true,
        ]);

        $published = EmailTemplate::create([
            'owner_id' => $other->id,
            'name' => 'Shared Published',
            'subject' => 'Hello',
            'html_content' => '<p>Shared</p>',
            'is_draft' => false,
        ]);

        $payload = [
            'name' => 'Template Access Campaign',
            'sender_identity_id' => $sender->id,
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
        ];

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/campaigns', [...$payload, 'email_template_id' => $foreignDraft->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email_template_id']);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/campaigns', [...$payload, 'email_template_id' => $published->id])
            ->assertCreated()
            ->assertJsonPath('data.email_template_id', $published->id);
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

    public function test_dashboard_yesterday_range_excludes_todays_campaigns(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $yesterday = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Yesterday Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'completed',
            'sent_count' => 4,
        ]);
        $yesterday->forceFill(['created_at' => now()->subDay()->setTime(12, 0, 0)])->save();

        $today = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Today Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'completed',
            'sent_count' => 9,
        ]);
        $today->forceFill(['created_at' => now()->setTime(12, 0, 0)])->save();

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/dashboard?range=yesterday')
            ->assertOk()
            ->assertJsonPath('summary.total_sent', 4);
    }

    public function test_cancelling_a_campaign_stops_in_progress_ai_generation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'AI Cancel Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
            'uses_ai_personalization' => true,
        ]);
        $job = AiGenerationJob::create([
            'campaign_id' => $campaign->id,
            'created_by' => $employee->id,
            'status' => 'running',
            'total_contacts' => 1,
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->completed_at);
    }

    public function test_changing_password_revokes_other_tokens_but_keeps_the_current_session(): void
    {
        $this->seed(DatabaseSeeder::class);

        $first = $this->postJson('/api/auth/login', [
            'email' => 'employee@vistaran.com',
            'password' => 'Employee@123456',
        ])->assertOk();
        $second = $this->postJson('/api/auth/login', [
            'email' => 'employee@vistaran.com',
            'password' => 'Employee@123456',
        ])->assertOk();

        $oldToken = $first->json('token');
        $currentToken = $second->json('token');

        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->postJson('/api/auth/change-password', [
                'current_password' => 'Employee@123456',
                'password' => 'Employee@654321',
                'password_confirmation' => 'Employee@654321',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$oldToken}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'employee@vistaran.com');

        $this->postJson('/api/auth/login', [
            'email' => 'employee@vistaran.com',
            'password' => 'Employee@654321',
        ])->assertOk();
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

    public function test_campaign_launch_requires_the_owner_to_still_be_assigned_the_sender(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'launch-sender@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Unassigned Sender Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
        ]);

        $employee->senderIdentities()->detach($sender->id);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/validate")
            ->assertOk()
            ->assertJsonPath('valid', false);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertStatus(422);

        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'launch-sender@example.com',
        ]);
    }

    public function test_group_add_rejects_soft_deleted_contacts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $group = ContactGroup::create([
            'owner_id' => $employee->id,
            'name' => 'Deleted Member List',
        ]);
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'deleted-member@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $contact->delete();

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/groups/{$group->id}/contacts", [
                'contact_ids' => [$contact->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_ids.0']);

        $this->assertDatabaseMissing('contact_group_members', [
            'contact_group_id' => $group->id,
            'contact_id' => $contact->id,
        ]);
    }

    public function test_eligible_contacts_exclude_suppressions_regardless_of_email_case(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'keep-me@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'Casey.Jones@Example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        Suppression::create([
            'email' => 'casey.jones@example.com',
            'reason' => 'unsubscribe',
            'status' => 'active',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Case Suppression Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'keep-me@example.com',
        ]);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'casey.jones@example.com',
        ]);
        $this->assertDatabaseMissing('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'Casey.Jones@Example.com',
        ]);
        $this->assertSame(1, (int) $campaign->fresh()->total_recipients);
    }

    public function test_ai_generation_cannot_start_after_a_campaign_has_launched(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'late-ai@example.com',
            'company' => 'Example Logistics',
            'website' => 'https://1.1.1.1',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        foreach (['queued', 'sending', 'paused'] as $status) {
            $campaign = Campaign::create([
                'user_id' => $employee->id,
                'sender_identity_id' => $sender->id,
                'name' => 'Late AI ' . $status,
                'subject' => 'Hello',
                'html_content' => '<p>Hello</p>',
                'status' => $status,
            ]);

            $this->actingAs($employee, 'sanctum')
                ->getJson("/api/campaigns/{$campaign->id}/ai-generation")
                ->assertOk()
                ->assertJsonPath('campaign_status', $status);

            $this->actingAs($employee, 'sanctum')
                ->postJson("/api/campaigns/{$campaign->id}/ai-generation", [
                    'research_depth' => 'standard',
                    'tone' => 'professional',
                    'length' => 'short',
                ])
                ->assertStatus(422);

            $this->assertFalse((bool) $campaign->fresh()->uses_ai_personalization);
            $this->assertDatabaseMissing('ai_generation_jobs', [
                'campaign_id' => $campaign->id,
            ]);
        }
    }

    public function test_manual_suppression_marks_matching_contacts_unsubscribed(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'Casey.Jones@Example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $bounced = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'already-bounced@example.com',
            'status' => 'bounced',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/suppressions', [
                'email' => 'casey.jones@example.com',
                'reason' => 'manual',
            ])
            ->assertCreated();

        $this->assertSame('unsubscribed', $contact->fresh()->status);
        $this->assertSame('opted_out', $contact->fresh()->consent_status);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/suppressions', [
                'email' => 'already-bounced@example.com',
                'reason' => 'manual',
            ])
            ->assertCreated();

        $this->assertSame('bounced', $bounced->fresh()->status);
    }

    public function test_send_job_skips_deleted_or_unsubscribed_contacts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $deleted = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'deleted-send@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $unsubscribed = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'opted-out-send@example.com',
            'status' => 'unsubscribed',
            'consent_status' => 'opted_out',
        ]);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Skip Ineligible Recipients',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'queued',
            'total_recipients' => 2,
        ]);

        $deletedRecipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $deleted->id,
            'email' => 'deleted-send@example.com',
            'status' => 'queued',
        ]);
        $unsubscribedRecipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $unsubscribed->id,
            'email' => 'opted-out-send@example.com',
            'status' => 'queued',
        ]);

        $deleted->delete();

        $this->mock(SesService::class, function ($mock) {
            $mock->shouldReceive('sendEmail')->never();
        });

        (new SendCampaignEmailJob($campaign->id, $deletedRecipient->id))->handle(
            app(SesService::class),
            app(\App\Services\TemplateRenderService::class),
            app(\App\Services\Tracking\ClickTracker::class)
        );
        (new SendCampaignEmailJob($campaign->id, $unsubscribedRecipient->id))->handle(
            app(SesService::class),
            app(\App\Services\TemplateRenderService::class),
            app(\App\Services\Tracking\ClickTracker::class)
        );

        $this->assertSame('skipped', $deletedRecipient->fresh()->status);
        $this->assertSame('skipped', $unsubscribedRecipient->fresh()->status);
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(0, (int) $campaign->fresh()->sent_count);
    }
}
