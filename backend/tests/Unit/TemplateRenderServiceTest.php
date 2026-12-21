<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Services\TemplateRenderService;
use Tests\TestCase;

class TemplateRenderServiceTest extends TestCase
{
    public function test_renders_variables_with_fallback_and_appends_unsubscribe_footer(): void
    {
        $service = new TemplateRenderService();
        $contact = new Contact([
            'first_name' => '',
            'last_name' => 'Sharma',
            'email' => 'rohit@example.com',
            'company' => 'Acme Corp',
        ]);

        $html = '<p>Hi {{first_name | default: "there"}}, welcome from {{company}}!</p>';
        $rendered = $service->render($html, $contact, 'https://example.com/unsub/abc');

        $this->assertStringContainsString('Hi there, welcome from Acme Corp!', $rendered);
        $this->assertStringContainsString('https://example.com/unsub/abc', $rendered);
        $this->assertStringContainsString('Unsubscribe', $rendered);
    }

    public function test_html_render_escapes_merge_fields_and_keeps_unsubscribe_token(): void
    {
        $service = new TemplateRenderService();
        $contact = new Contact([
            'first_name' => '<script>alert(1)</script>',
            'email' => 'rohit@example.com',
        ]);

        $html = '<p>Hi {{first_name}}</p><a href="{{unsubscribe_url}}">Unsubscribe</a>';
        $rendered = $service->render($html, $contact, 'https://example.com/unsub/abc');

        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringContainsString('https://example.com/unsub/abc', $rendered);
        $this->assertStringNotContainsString('Vistaran Technologies', $rendered);
    }
}
