<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Services\Ses\SesService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TemplateAndFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_supports_sample_csv_columns_including_phone_and_website(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'employee@vistaran.com')->first();

        $csv = implode("\n", [
            'email,first_name,last_name,company,job_title,phone,website,country,city',
            'alice@example.com,Alice,Johnson,Acme Logistics,Operations Manager,+1-555-0101,https://acme.example,United States,Austin',
            '',
        ]);
        $file = UploadedFile::fake()->createWithContent('sample-contacts.csv', $csv);

        $this->actingAs($employee, 'sanctum')
            ->post('/api/contacts/import-csv', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('report.total_rows', 1)
            ->assertJsonPath('report.imported', 1);

        $contact = Contact::where('email', 'alice@example.com')->first();
        $this->assertNotNull($contact);
        $this->assertSame('+1-555-0101', $contact->phone);
        $this->assertSame('https://acme.example', $contact->website);
    }

    public function test_sender_identity_store_returns_verification_timing_message(): void
    {
        $this->seed(DatabaseSeeder::class);
        $manager = User::where('email', 'manager@vistaran.com')->first();

        $this->mock(SesService::class, function ($mock) {
            $mock->shouldReceive('verifyEmailIdentity')
                ->once()
                ->andReturn(['success' => true, 'mock' => true, 'verification_status' => 'pending']);
        });

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/senders', [
                'display_name' => 'New Outreach',
                'email' => 'new-outreach@vistaran.com',
            ])
            ->assertStatus(201)
            ->assertJsonPath('message', 'Sender identity added. It will be verified in a few minutes.');
    }

    public function test_ai_template_generation_uses_grapesjs_context_and_sanitizes_html(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'employee@vistaran.com')->first();

        config([
            'ai.deepseek.api_key' => null,
            'ai.gemini.api_key' => null,
        ]);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/templates/ai-generate', ['prompt' => 'B2B intro template'])
            ->assertStatus(422);

        config([
            'ai.default_provider' => 'deepseek',
            'ai.writing_provider' => 'deepseek',
            'ai.deepseek.api_key' => 'test-deepseek-key',
            'ai.deepseek.model' => 'deepseek-chat',
        ]);

        $capturedSystemPrompt = '';
        Http::fake(function ($request) use (&$capturedSystemPrompt) {
            $payload = json_decode($request->body(), true);
            $capturedSystemPrompt = $payload['messages'][0]['content'] ?? '';

            return Http::response([
                'model' => 'deepseek-chat',
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 120],
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'name' => 'Cloud Audit Outreach',
                            'subject' => 'Quick question for {{company}}',
                            'category' => 'outreach',
                            'html' => '<table class="email-wrapper" width="100%"><tr><td><p onclick="alert(1)">Hi {{first_name}},</p><script>alert(1)</script><p><a class="button" href="https://vistaran.com">Book Call</a></p></td></tr></table>',
                            'css' => '.button { background-color: #2563eb; color: #ffffff; padding: 12px 24px; } @import url("https://evil.test/x.css");',
                            'plain_text' => 'Hi {{first_name}}',
                        ]),
                    ],
                ]],
            ], 200);
        });

        $response = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/templates/ai-generate', [
                'prompt' => 'Create a B2B cloud audit outreach template',
                'tone' => 'professional',
                'category' => 'outreach',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Cloud Audit Outreach')
            ->assertJsonPath('data.category', 'outreach');

        $this->assertStringContainsString('grapesjs-preset-newsletter', $capturedSystemPrompt);
        $html = $response->json('data.html');
        $css = $response->json('data.css');
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('<a class="button"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('@import', $css);
    }

    public function test_employee_can_send_test_email_from_template(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $sender = \App\Models\SenderIdentity::firstOrFail();
        $template = \App\Models\EmailTemplate::create([
            'owner_id' => $employee->id,
            'name' => 'Welcome Template',
            'subject' => 'Hello {{first_name}}',
            'html_content' => '<p>Hi {{first_name}} from {{company}}</p>',
            'is_draft' => true,
        ]);

        $sesMock = \Mockery::mock(\App\Services\Ses\SesService::class);
        $sesMock->shouldReceive('sendEmail')
            ->twice()
            ->withArgs(function (...$args) {
                return $args[3] === 'qa@example.com'
                    && $args[4] === '[TEST] Hello Test'
                    && str_contains($args[5], 'Hi Test from Vistaran Technologies');
            })
            ->andReturn(['success' => true, 'mock' => true, 'message_id' => 'test-msg-1']);

        $this->app->instance(\App\Services\Ses\SesService::class, $sesMock);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/templates/{$template->id}/test-send", [
                'to_email' => 'qa@example.com',
                'sender_identity_id' => $sender->id,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Test email sent to qa@example.com.');

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/templates/test-send', [
                'to_email' => 'qa@example.com',
                'sender_identity_id' => $sender->id,
                'subject' => 'Hello {{first_name}}',
                'html_content' => '<p>Hi {{first_name}} from {{company}}</p>',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Test email sent to qa@example.com.');
    }
}
