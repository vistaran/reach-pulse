<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\SenderIdentity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_can_read_kpi_and_campaign_tracking_with_api_key(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'Agent Visible Campaign',
            'subject' => 'Hello',
            'html_content' => '<p>Secret body</p>',
            'status' => 'completed',
            'total_recipients' => 4,
            'sent_count' => 4,
            'delivered_count' => 3,
            'unique_open_count' => 2,
            'unique_click_count' => 1,
        ]);

        $this->getJson('/api/agent/tracking')->assertUnauthorized();

        $this->withHeader('X-Api-Key', 'wrong-key')
            ->getJson('/api/agent/tracking')
            ->assertUnauthorized();

        $response = $this->withHeader('X-Api-Key', 'test-agent-key')
            ->getJson('/api/agent/tracking?campaign_id=' . $campaign->id);

        $response->assertOk()
            ->assertJsonPath('kpi.campaigns', 1)
            ->assertJsonPath('kpi.sent', 4)
            ->assertJsonPath('kpi.delivered', 3)
            ->assertJsonPath('kpi.unique_opens', 2)
            ->assertJsonPath('kpi.open_rate', 66.67)
            ->assertJsonPath('campaigns.0.id', $campaign->id)
            ->assertJsonPath('campaigns.0.name', 'Agent Visible Campaign')
            ->assertJsonPath('campaigns.0.tracking.unique_clicks', 1)
            ->assertJsonMissingPath('campaigns.0.html_content');
    }
}
