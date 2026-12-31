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

    public function test_queued_campaign_cannot_add_or_remove_attachments(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = SenderIdentity::firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Queued Attachment Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Hi</p>',
            'status' => 'queued',
            'type' => 'outreach',
        ]);

        $existing = CampaignAttachment::create([
            'campaign_id' => $campaign->id,
            'campaign_email_draft_id' => null,
            'uploaded_by' => $employee->id,
            'disk' => 'local',
            'path' => 'campaign-attachments/queued/deck.pdf',
            'original_name' => 'deck.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
        ]);
        Storage::disk('local')->put($existing->path, 'pdf-bytes');

        $pdf = UploadedFile::fake()->create('late.pdf', 40, 'application/pdf');
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/attachments", ['file' => $pdf])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Attachments cannot be modified for this campaign status.');

        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/campaign-attachments/{$existing->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Attachments cannot be removed for this campaign status.');

        $this->assertDatabaseHas('campaign_attachments', ['id' => $existing->id]);
        Storage::disk('local')->assertExists($existing->path);
    }
}
