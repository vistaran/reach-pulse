<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\User;
use App\Services\Campaign\CampaignSendingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledCampaignAndQuotaResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_due_scheduled_campaign_without_recipients_is_marked_failed(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();

        $campaign = $this->scheduledCampaign($employee, $sender, now()->subMinute());
        $future = $this->scheduledCampaign($employee, $sender, now()->addDay(), 'Future Outreach');

        app(CampaignSendingService::class)->launchDueScheduledCampaigns();

        $campaign->refresh();
        $future->refresh();

        $this->assertSame('failed', $campaign->status);
        $this->assertNotNull($campaign->pause_reason);
        $this->assertSame(0, $campaign->total_recipients);
        $this->assertSame('scheduled', $future->status);
    }

    public function test_due_scheduled_campaign_with_a_recipient_sends(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'due@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = $this->scheduledCampaign($employee, $sender, now()->subMinute());

        app(CampaignSendingService::class)->launchDueScheduledCampaigns();

        $campaign->refresh();

        $this->assertSame('completed', $campaign->status);
        $this->assertSame(1, $campaign->total_recipients);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'due@example.com',
            'status' => 'sent',
        ]);
    }

    public function test_launch_with_no_eligible_contacts_does_not_stay_queued(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Empty Draft',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => 'draft',
        ]);

        app(CampaignSendingService::class)->launch($campaign);

        $campaign->refresh();

        $this->assertSame('failed', $campaign->status);
        $this->assertSame('No eligible recipients were available to send.', $campaign->pause_reason);
        $this->assertSame(0, Campaign::find($campaign->id)->recipients()->count());
    }

    public function test_failed_campaign_can_launch_after_a_recipient_is_added(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();

        $campaign = $this->scheduledCampaign($employee, $sender, now()->subMinute());
        app(CampaignSendingService::class)->launchDueScheduledCampaigns();
        $campaign->refresh();
        $this->assertSame('failed', $campaign->status);

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'later@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertOk();

        $campaign->refresh();
        $this->assertSame('completed', $campaign->status);
        $this->assertNull($campaign->pause_reason);
        $this->assertSame(1, $campaign->sent_count);
    }

    public function test_daily_counter_reset_skips_senders_already_reset_today(): void
    {
        $this->seed(DatabaseSeeder::class);

        $today = SenderIdentity::where('email', 'outreach@vistaran.com')->firstOrFail();
        $yesterday = SenderIdentity::where('email', 'sales@vistaran.com')->firstOrFail();
        $unset = SenderIdentity::where('email', 'manager@vistaran.com')->firstOrFail();

        $today->update([
            'daily_sent' => 12,
            'daily_sent_reset_date' => now()->toDateString(),
        ]);
        $yesterday->update([
            'daily_sent' => 7,
            'daily_sent_reset_date' => now()->subDay()->toDateString(),
        ]);
        $unset->update([
            'daily_sent' => 3,
            'daily_sent_reset_date' => null,
        ]);

        $reset = SenderIdentity::resetStaleDailyCounters();

        $today->refresh();
        $yesterday->refresh();
        $unset->refresh();

        $this->assertSame(2, $reset);
        $this->assertSame(12, $today->daily_sent);
        $this->assertSame(0, $yesterday->daily_sent);
        $this->assertSame(now()->toDateString(), $yesterday->daily_sent_reset_date?->toDateString());
        $this->assertSame(0, $unset->daily_sent);
        $this->assertSame(now()->toDateString(), $unset->daily_sent_reset_date?->toDateString());
    }

    private function scheduledCampaign(User $user, SenderIdentity $sender, $when, string $name = 'Scheduled Outreach'): Campaign
    {
        return Campaign::create([
            'user_id' => $user->id,
            'sender_identity_id' => $sender->id,
            'name' => $name,
            'subject' => 'Hello {{first_name}}',
            'html_content' => '<p>Hi {{first_name}}</p>',
            'status' => 'scheduled',
            'scheduled_at' => $when,
        ]);
    }
}
