<?php

namespace Tests\Feature;

use App\Models\AiGenerationLog;
use App\Models\Campaign;
use App\Models\CampaignEmailDraft;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\SenderIdentity;
use App\Models\Suppression;
use App\Models\User;
use App\Services\Ai\AIProviderManager;
use App\Services\Ai\PromptVersions;
use App\Services\Research\CompanyResearchService;
use App\Services\Ses\SesService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class AiEmailGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_generation_is_individual_cached_and_only_approved_drafts_are_sent(): void
    {
        [$employee, $campaign, $contact] = $this->campaignWithContact();
        $this->fakeProviders();

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/ai-generation", [
                'research_depth' => 'standard',
                'tone' => 'professional',
                'length' => 'short',
                'instructions' => 'Introduce software services without hype.',
                'objective' => 'Start a conversation',
            ])
            ->assertStatus(202);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/ai-generation", [
                'research_depth' => 'standard',
                'tone' => 'professional',
                'length' => 'short',
            ])
            ->assertStatus(409);

        $draft = CampaignEmailDraft::where('contact_id', $contact->id)->first();
        $this->assertNotNull($draft);
        $this->assertSame('ready', $draft->status);
        $this->assertSame('Freight timing', $draft->subject);
        $this->assertNotEmpty($draft->companyResearch->source_urls);
        $this->assertSame('completed', $draft->companyResearch->research_status);
        $this->assertDatabaseMissing('campaign_recipients', ['campaign_id' => $campaign->id]);
        $this->assertStringNotContainsString('test-deepseek-key', json_encode(AiGenerationLog::all()->toArray()));

        $before = Http::recorded()->count();
        app(CompanyResearchService::class)->research($contact->fresh(), $draft->generationJob);
        $this->assertSame($before, Http::recorded()->count());

        $captured = [];
        $this->mock(SesService::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('sendEmail')->once()->withArgs(function ($account, $from, $name, $to, $subject, $html) use (&$captured) {
                $captured = compact('subject', 'html');

                return $to === 'alice@example.com';
            })->andReturn(['success' => true, 'message_id' => 'mock-ai-1', 'mock' => true]);
        });

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertOk();

        $this->assertStringContainsString('freight services', $captured['html']);
        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'alice@example.com',
            'status' => 'sent',
            'subject_override' => 'Freight timing',
        ]);
        $this->assertSame('sent', $draft->fresh()->status);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertStatus(422);
    }

    public function test_suppressed_and_unsubscribed_contacts_are_not_sent(): void
    {
        [$employee, $campaign, $contact] = $this->campaignWithContact();
        $draft = $this->readyDraft($campaign, $contact);

        Suppression::create([
            'email' => 'alice@example.com',
            'reason' => 'hard_bounce',
            'status' => 'active',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertStatus(422);
        $this->assertDatabaseMissing('campaign_recipients', ['email' => 'alice@example.com']);

        $draft->update(['status' => 'ready']);
        Suppression::query()->delete();
        $contact->update(['consent_status' => 'opted_out']);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertStatus(422);
        $this->assertDatabaseMissing('campaign_recipients', ['email' => 'alice@example.com']);
    }

    public function test_employees_cannot_review_another_users_drafts_and_can_edit_their_own(): void
    {
        [$employee, $campaign, $contact] = $this->campaignWithContact();
        $draft = $this->readyDraft($campaign, $contact, 'needs_revision');
        $other = User::where('email', 'sales.rep@vistaran.com')->first();

        $this->actingAs($other, 'sanctum')
            ->getJson("/api/campaigns/{$campaign->id}/email-drafts")
            ->assertForbidden();

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/campaign-email-drafts/{$draft->id}", [
                'subject' => 'Edited subject',
                'email_body' => '<p>Hi Alice,</p><script>alert(1)</script><p>A shorter note.</p>',
            ])
            ->assertOk()
            ->assertJsonPath('data.subject', 'Edited subject')
            ->assertJsonPath('data.human_edited', true);

        $this->assertStringNotContainsString('<script', CampaignEmailDraft::find($draft->id)->email_body);

        $draft->update(['status' => 'pending', 'subject' => null, 'email_body' => null, 'human_edited' => false]);
        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaign-email-drafts/{$draft->id}/approve")
            ->assertStatus(422);
    }

    public function test_bulk_approval_requires_confirmation_and_quality_pass(): void
    {
        [$employee, $campaign, $contact] = $this->campaignWithContact();
        $second = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Rae',
            'email' => 'rae@example.com',
            'company' => 'Other Co',
            'website' => 'https://1.1.1.1',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $campaign->target_group_ids = [];
        $good = $this->readyDraft($campaign, $contact);
        $bad = $this->readyDraft($campaign, $second, 'needs_revision');
        $bad->update(['quality_review' => ['status' => 'needs_revision', 'score' => 40]]);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/email-drafts/bulk-approve", [])
            ->assertStatus(422);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/campaigns/{$campaign->id}/email-drafts/bulk-approve", ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('queued', 1);

        $this->assertSame('sent', $good->fresh()->status);
        $this->assertSame('needs_revision', $bad->fresh()->status);
    }

    public function test_provider_falls_back_and_invalid_json_is_rejected(): void
    {
        config([
            'ai.fallback_provider' => 'gemini',
            'ai.gemini.api_key' => 'test-gemini-key',
            'ai.gemini.model' => 'gemini-2.0-flash',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.deepseek.com')) {
                return Http::response('down', 500);
            }
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response([
                    'modelVersion' => 'gemini-2.0-flash',
                    'usageMetadata' => ['promptTokenCount' => 4, 'candidatesTokenCount' => 5],
                    'candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]],
                ], 200);
            }

            return Http::response('missing', 404);
        });

        $result = app(AIProviderManager::class)->complete('research', 'Return JSON.', 'Hello', PromptVersions::RESEARCH);
        $this->assertTrue($result['data']['ok']);
        $this->assertSame('gemini', $result['provider']);
        $this->assertStringNotContainsString('test-gemini-key', json_encode(AiGenerationLog::all()->toArray()));

        Http::fake([
            'https://api.deepseek.com/*' => Http::response([
                'model' => 'deepseek-chat',
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
                'choices' => [['message' => ['content' => 'not-json']]],
            ], 200),
        ]);
        config(['ai.fallback_provider' => null]);

        $this->expectException(\App\Exceptions\AiException::class);
        app(AIProviderManager::class)->complete('review', 'Return JSON.', 'Hello', PromptVersions::REVIEW);
    }

    public function test_admin_can_save_ai_settings_without_exposing_keys(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@vistaran.com')->first();
        $employee = User::where('email', 'vandanaba@vistaran.com')->first();

        $this->actingAs($employee, 'sanctum')->getJson('/api/settings/ai')->assertForbidden();

        $this->actingAs($admin, 'sanctum')->putJson('/api/settings/ai', [
            'default_provider' => 'deepseek',
            'research_provider' => 'deepseek',
            'writing_provider' => 'deepseek',
            'review_provider' => 'deepseek',
            'deepseek_model' => 'deepseek-chat',
            'deepseek_api_key' => 'sk-super-secret',
            'firecrawl_base_url' => 'https://firecrawl.example.com',
            'company_name' => 'Vistaran Technologies',
            'max_pages' => 4,
        ])->assertOk()->assertJsonPath('data.deepseek_configured', true);

        $this->assertStringNotContainsString('sk-super-secret', $this->actingAs($admin, 'sanctum')->getJson('/api/settings/ai')->getContent());
    }

    /**
     * @return array{0: User, 1: Campaign, 2: Contact}
     */
    private function campaignWithContact(): array
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'vandanaba@vistaran.com')->first();
        $sender = SenderIdentity::where('email', 'outreach@vistaran.com')->first();
        $contact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Alice',
            'email' => 'alice@example.com',
            'company' => 'Example Logistics',
            'job_title' => 'Operations Manager',
            'website' => 'https://1.1.1.1',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $group = ContactGroup::create(['owner_id' => $employee->id, 'name' => 'Logistics']);
        $contact->groups()->attach($group->id);

        $campaign = Campaign::create([
            'user_id' => $employee->id,
            'sender_identity_id' => $sender->id,
            'name' => 'AI Outreach',
            'subject' => 'Hello {{first_name}}',
            'html_content' => '<p>Hi {{first_name}}</p>',
            'target_group_ids' => [$group->id],
            'status' => 'draft',
            'type' => 'outreach',
        ]);

        return [$employee, $campaign, $contact];
    }

    private function readyDraft(Campaign $campaign, Contact $contact, string $status = 'ready'): CampaignEmailDraft
    {
        return CampaignEmailDraft::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'subject' => 'Freight timing',
            'email_body' => '<p>Hi Alice,</p><p>Your freight services caught my eye.</p>',
            'status' => $status,
            'quality_review' => ['status' => 'approved', 'score' => 90],
            'quality_score' => 90,
            'research_key' => 'domain:1.1.1.1',
        ]);
    }

    private function fakeProviders(): void
    {
        $research = json_encode([
            'company_name' => 'Example Logistics',
            'website' => 'https://1.1.1.1/',
            'industry' => 'Logistics',
            'business_summary' => 'Example Logistics provides freight services.',
            'products_and_services' => ['freight services'],
            'verified_observations' => [[
                'observation' => 'Example Logistics provides freight services.',
                'source_url' => 'https://1.1.1.1/about',
                'confidence' => 'high',
            ]],
            'potential_pain_points' => ['Manual scheduling'],
            'relevant_services' => ['Software'],
            'personalisation_opportunities' => ['Operations'],
            'research_confidence' => 'high',
            'research_status' => 'completed',
        ]);
        $email = json_encode([
            'contact_id' => 1,
            'subject' => 'Freight timing',
            'email_body' => '<p>Hi Alice,</p><p>Example Logistics provides freight services, so I wanted to ask about scheduling.</p>',
            'personalisation_summary' => 'Mentions freight services from the about page.',
            'facts_used' => ['Example Logistics provides freight services.'],
            'source_urls' => ['https://1.1.1.1/about'],
            'confidence' => 'high',
            'generation_status' => 'completed',
        ]);
        $review = json_encode([
            'status' => 'approved',
            'score' => 90,
            'accuracy_score' => 95,
            'personalisation_score' => 84,
            'readability_score' => 88,
            'issues' => [],
            'suggestions' => [],
            'review_summary' => 'The freight claim is sourced.',
        ]);

        Http::fake(function ($request) use ($research, $email, $review) {
            $url = $request->url();
            if (str_contains($url, '/map')) {
                return Http::response(['links' => ['https://1.1.1.1/about']], 200);
            }
            if (str_contains($url, '/scrape')) {
                return Http::response([
                    'success' => true,
                    'data' => [
                        'markdown' => "# About\nExample Logistics provides freight services.",
                        'metadata' => ['title' => 'About', 'sourceURL' => 'https://1.1.1.1/about'],
                    ],
                ], 200);
            }
            if (str_contains($url, 'api.deepseek.com')) {
                $body = $request->body();
                $content = str_contains($body, 'company research analyst')
                    ? $research
                    : (str_contains($body, 'You review a sales email') ? $review : $email);

                return Http::response([
                    'model' => 'deepseek-chat',
                    'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 18],
                    'choices' => [['message' => ['content' => $content]]],
                ], 200);
            }

            return Http::response('unexpected', 500);
        });
    }
}
