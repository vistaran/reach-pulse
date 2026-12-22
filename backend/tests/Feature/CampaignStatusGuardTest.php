<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\SenderIdentity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignStatusGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_pause_and_cancel_reject_invalid_campaign_states(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $draft = $this->makeCampaign($employee->id, $sender->id, 'draft');
        $completed = $this->makeCampaign($employee->id, $sender->id, 'completed');
        $sending = $this->makeCampaign($employee->id, $sender->id, 'sending');

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$draft->id}/pause")
            ->assertStatus(422);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$completed->id}/cancel")
            ->assertStatus(422);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$sending->id}/pause")
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');
    }

    public function test_cancelled_campaign_cannot_be_relaunched(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'launch-guard@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $campaign = $this->makeCampaign($employee->id, $sender->id, 'cancelled');

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/launch")
            ->assertStatus(422);

        $this->assertSame('cancelled', $campaign->fresh()->status);
    }

    private function makeCampaign(int $userId, int $senderId, string $status): Campaign
    {
        return Campaign::create([
            'user_id' => $userId,
            'sender_identity_id' => $senderId,
            'name' => 'Status Guard ' . $status,
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
            'status' => $status,
        ]);
    }
}
