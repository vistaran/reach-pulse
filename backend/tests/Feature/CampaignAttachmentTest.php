<?php

namespace Tests\Feature;

use App\Jobs\SendCampaignEmailJob;
use App\Models\AwsSesAccount;
use App\Models\Campaign;
use App\Models\CampaignAttachment;
use App\Models\CampaignEmailDraft;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\User;
use App\Services\Ses\SesService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class CampaignAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_upload_and_delete_campaign_and_draft_attachments(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Attachment Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'draft',
            'type' => 'outreach',
        ]);

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'lead@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $draft = CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'subject' => 'Draft subject',
            'email_body' => '<p>Draft body</p>',
            'status' => 'ready',
        ]);

        $pdf = UploadedFile::fake()->create('brochure.pdf', 120, 'application/pdf');
        $res = $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/attachments", ['file' => $pdf])
            ->assertCreated();

        $campaignAttId = $res->json('data.id');
        $campaignAtt = CampaignAttachment::findOrFail($campaignAttId);
        Storage::disk('local')->assertExists($campaignAtt->path);

        $draftFile = UploadedFile::fake()->create('proposal.pdf', 80, 'application/pdf');
        $draftRes = $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/attachments", ['file' => $draftFile])
            ->assertCreated();

        $draftAttId = $draftRes->json('data.id');
        $draftAtt = CampaignAttachment::findOrFail($draftAttId);
        Storage::disk('local')->assertExists($draftAtt->path);

        // Unauthorized user cannot view, delete, or upload
        $this->actingAs($other, 'sanctum')
            ->get("/api/campaign-attachments/{$draftAttId}")
            ->assertForbidden();

        $this->actingAs($other, 'sanctum')
            ->deleteJson("/api/campaign-attachments/{$draftAttId}")
            ->assertForbidden();

        // Owner can view attachment
        $this->actingAs($employee, 'sanctum')
            ->get("/api/campaign-attachments/{$draftAttId}")
            ->assertOk();

        // Disallowed file type rejected
        $badFile = UploadedFile::fake()->create('malware.exe', 10, 'application/octet-stream');
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/attachments", ['file' => $badFile])
            ->assertStatus(422);

        // Owner can delete attachment
        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/campaign-attachments/{$draftAttId}")
            ->assertOk();

        $this->assertDatabaseMissing('campaign_attachments', ['id' => $draftAttId]);
        Storage::disk('local')->assertMissing($draftAtt->path);
    }

    public function test_send_campaign_email_job_passes_campaign_and_draft_attachments_to_ses(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Send With Attachments',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'queued',
            'type' => 'outreach',
        ]);

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'lead@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $draft = CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'subject' => 'Draft subject',
            'email_body' => '<p>Draft body</p>',
            'status' => 'queued',
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'ai_draft_id' => $draft->id,
            'email' => $contact->email,
            'subject_override' => $draft->subject,
            'html_override' => $draft->email_body,
            'status' => 'queued',
        ]);

        CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'disk' => 'local',
            'path' => 'campaign-attachments/1/deck.pdf',
            'original_name' => 'deck.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
        ]);

        CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => $draft->id,
            'disk' => 'local',
            'path' => 'campaign-attachments/1/drafts/1/quote.pdf',
            'original_name' => 'quote.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 50,
        ]);

        $sesMock = Mockery::mock(SesService::class);
        $sesMock->shouldReceive('sendEmail')
            ->once()
            ->withArgs(function (...$args) {
                $attachments = $args[10] ?? $args['attachments'] ?? [];
                return count($attachments) === 2;
            })
            ->andReturn(['success' => true, 'mock' => true, 'message_id' => 'msg-123']);

        $this->app->instance(SesService::class, $sesMock);

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient->id);
    }

    public function test_retry_failed_requeues_only_failed_recipients(): void
    {
        $this->seed(DatabaseSeeder::class);
        Bus::fake();

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Retry Failed Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'completed',
            'type' => 'outreach',
        ]);

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'ok@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $c2 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'fail@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $delivered = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $c1->id,
            'email' => $c1->email,
            'status' => 'delivered',
        ]);

        $failed = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $c2->id,
            'email' => $c2->email,
            'status' => 'failed',
            'bounce_reason' => 'AccessDeniedException',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/retry-failed")
            ->assertOk()
            ->assertJsonPath('retried', 1);

        $this->assertSame('queued', $campaign->fresh()->status);
        $this->assertSame('delivered', $delivered->fresh()->status);
        $this->assertSame('queued', $failed->fresh()->status);
        $this->assertNull($failed->fresh()->bounce_reason);

        Bus::assertDispatched(SendCampaignEmailJob::class, 1);
    }

    public function test_employee_can_list_drafted_contacts_and_attach_per_contact_files(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Per Contact Attachment Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'draft',
            'type' => 'outreach',
        ]);

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Alice',
            'email' => 'alice@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $c2 = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Bob',
            'email' => 'bob@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $image = UploadedFile::fake()->image('alice-card.png', 100, 100);
        $res = $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/contacts/{$c1->id}/attachments", ['file' => $image])
            ->assertCreated();

        $attId = $res->json('data.id');
        $att = CampaignAttachment::findOrFail($attId);
        $this->assertSame($c1->id, $att->contact_id);
        Storage::disk('local')->assertExists($att->path);

        // Unauthorized user cannot attach to contact or list campaign contacts
        $this->actingAs($other, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/contacts/{$c1->id}/attachments", ['file' => $image])
            ->assertForbidden();

        $this->actingAs($other, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts")
            ->assertForbidden();

        // Owner sees drafted contacts and their individual attachments
        $listRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts")
            ->assertOk()
            ->assertJsonPath('mode', 'drafted')
            ->assertJsonPath('contact_attachments_count', 1);

        $rows = collect($listRes->json('data'));
        $aliceRow = $rows->firstWhere('email', 'alice@example.com');
        $bobRow = $rows->firstWhere('email', 'bob@example.com');

        $this->assertCount(1, $aliceRow['attachments']);
        $this->assertSame('alice-card.png', $aliceRow['attachments'][0]['original_name']);
        $this->assertCount(0, $bobRow['attachments']);

        // Filter by with_attachments / without_attachments
        $withRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts?attachment_filter=with_attachments")
            ->assertOk();
        $this->assertSame(['alice@example.com'], collect($withRes->json('data'))->pluck('email')->all());

        $withoutRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts?attachment_filter=without_attachments")
            ->assertOk();
        $this->assertSame(['bob@example.com'], collect($withoutRes->json('data'))->pluck('email')->all());
    }

    public function test_send_campaign_email_job_includes_contact_attachments_only_for_that_contact(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Send Per Contact Attachments',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'queued',
            'type' => 'outreach',
        ]);

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'alice@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $c2 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'bob@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $recipient1 = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $c1->id,
            'email' => $c1->email,
            'status' => 'queued',
        ]);

        CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'contact_id' => null,
            'disk' => 'local',
            'path' => 'campaign-attachments/1/shared.pdf',
            'original_name' => 'shared.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
        ]);

        CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'contact_id' => $c1->id,
            'disk' => 'local',
            'path' => 'campaign-attachments/1/contacts/1/alice.png',
            'original_name' => 'alice.png',
            'mime_type' => 'image/png',
            'size_bytes' => 50,
        ]);

        CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'contact_id' => $c2->id,
            'disk' => 'local',
            'path' => 'campaign-attachments/1/contacts/2/bob.png',
            'original_name' => 'bob.png',
            'mime_type' => 'image/png',
            'size_bytes' => 50,
        ]);

        $sesMock = Mockery::mock(SesService::class);
        $sesMock->shouldReceive('sendEmail')
            ->once()
            ->withArgs(function (...$args) {
                $attachments = $args[10] ?? $args['attachments'] ?? [];
                $names = array_map(fn ($a) => $a->original_name, $attachments);
                sort($names);
                return $names === ['alice.png', 'shared.pdf'];
            })
            ->andReturn(['success' => true, 'mock' => true, 'message_id' => 'msg-456']);

        $this->app->instance(SesService::class, $sesMock);

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient1->id);
    }

    public function test_employee_can_edit_delete_and_skip_contacts_on_draft_campaign(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Draft Edit Test',
            'subject' => 'Old Subject',
            'html_content' => '<p>Old Body</p>',
            'status' => 'draft',
            'type' => 'outreach',
        ]);

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'keep@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $c2 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'skip@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        // Edit draft
        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/campaigns/{$campaign->id}", [
                'name' => 'Updated Draft Name',
                'subject' => 'New Subject',
                'html_content' => '<p>New Body</p>',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Draft Name')
            ->assertJsonPath('data.subject', 'New Subject');

        // Toggle exclude contact
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/contacts/{$c2->id}/toggle-exclude")
            ->assertOk()
            ->assertJsonPath('excluded', true);

        // Validate only counts non-excluded contact (1 instead of 2)
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/validate")
            ->assertOk()
            ->assertJsonPath('eligible_recipients', 1);

        // Contacts endpoint still lists both with is_excluded flag
        $contactsRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts")
            ->assertOk();
        $rows = collect($contactsRes->json('data'));
        $this->assertFalse($rows->firstWhere('email', 'keep@example.com')['is_excluded']);
        $this->assertTrue($rows->firstWhere('email', 'skip@example.com')['is_excluded']);

        // Delete draft
        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/campaigns/{$campaign->id}")
            ->assertOk();

        $this->assertSoftDeleted('campaigns', ['id' => $campaign->id]);
    }

    public function test_employee_can_customize_email_per_contact_and_launch_uses_override(): void
    {
        $this->seed(DatabaseSeeder::class);
        Bus::fake();

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Per Contact Email Override',
            'subject' => 'Default Subject',
            'html_content' => '<p>Default Body</p>',
            'status' => 'draft',
            'type' => 'outreach',
        ]);

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'vip@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $c2 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'standard@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/campaigns/{$campaign->id}/contacts/{$c1->id}/override", [
                'subject' => 'VIP Subject',
                'html_content' => '<p>VIP Body</p>',
            ])
            ->assertOk();

        $contactsRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/contacts")
            ->assertOk();
        $rows = collect($contactsRes->json('data'));
        $vipRow = $rows->firstWhere('email', 'vip@example.com');
        $stdRow = $rows->firstWhere('email', 'standard@example.com');

        $this->assertTrue($vipRow['has_custom_email']);
        $this->assertSame('VIP Subject', $vipRow['custom_subject']);
        $this->assertFalse($stdRow['has_custom_email']);

        // Launch and verify recipient overrides
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'contact_id' => $c1->id,
            'subject_override' => 'VIP Subject',
            'html_override' => '<p>VIP Body</p>',
        ]);
        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'contact_id' => $c2->id,
            'subject_override' => null,
            'html_override' => null,
        ]);
    }

    public function test_employee_can_target_individual_contacts_on_campaign(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $c1 = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'picked@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'notpicked@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $res = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/campaigns', [
                'name' => 'Individual Contacts Campaign',
                'sender_identity_id' => $sender->id,
                'target_group_ids' => [],
                'target_contact_ids' => [$c1->id],
                'subject' => 'Hello',
                'html_content' => '<p>Hi there</p>',
                'type' => 'outreach',
            ])
            ->assertCreated();

        $campaignId = $res->json('data.id');

        $contactsRes = $this->actingAs($employee, 'sanctum')
            ->getJson("/api/campaigns/{$campaignId}/contacts")
            ->assertOk();

        $emails = collect($contactsRes->json('data'))->pluck('email')->all();
        $this->assertSame(['picked@example.com'], $emails);
    }

    public function test_campaign_stores_and_passes_cc_emails_to_ses(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $res = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/campaigns', [
                'name' => 'CC Campaign',
                'sender_identity_id' => $sender->id,
                'cc_emails' => ['Manager@Example.com', 'team@example.com', 'manager@example.com'],
                'subject' => 'Hello',
                'html_content' => '<p>Hi</p>',
                'type' => 'outreach',
            ])
            ->assertCreated();

        $campaignId = $res->json('data.id');
        $campaign = Campaign::findOrFail($campaignId);
        $this->assertSame(['manager@example.com', 'team@example.com'], $campaign->cc_emails);

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'lead@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign->update(['status' => 'queued']);
        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => $contact->email,
            'status' => 'queued',
        ]);

        $sesMock = Mockery::mock(SesService::class);
        $sesMock->shouldReceive('sendEmail')
            ->once()
            ->withArgs(function (...$args) {
                $cc = $args[11] ?? $args['cc'] ?? [];
                return $cc === ['manager@example.com', 'team@example.com'];
            })
            ->andReturn(['success' => true, 'mock' => true, 'message_id' => 'msg-cc']);

        $this->app->instance(SesService::class, $sesMock);

        SendCampaignEmailJob::dispatchSync($campaign->id, $recipient->id);
    }
}
