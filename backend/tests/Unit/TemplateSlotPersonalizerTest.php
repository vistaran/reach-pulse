<?php

namespace Tests\Unit;

use App\Services\Email\TemplateSlotPersonalizer;
use App\Support\HtmlSanitizer;
use Tests\TestCase;

class TemplateSlotPersonalizerTest extends TestCase
{
    public function test_extracts_and_applies_slots_while_preserving_table_layout_styles_and_images(): void
    {
        $personalizer = new TemplateSlotPersonalizer(new HtmlSanitizer());

        $template = '<table width="600" style="border:1px solid #eee"><tr><td>'
            . '<img src="https://example.com/logo.png" alt="Logo" />'
            . '<h1 style="color:#111">Generic Heading</h1>'
            . '<p style="font-size:14px">Hi {{first_name}}, we help businesses grow.</p>'
            . '<p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>'
            . '</td></tr></table>';

        $this->assertFalse($personalizer->hasExplicitPlaceholders($template));

        $slots = $personalizer->extractSlots($template);
        $this->assertCount(2, $slots);
        $this->assertSame('Generic Heading', $slots['slot_1']);
        $this->assertStringContainsString('Hi {{first_name}}', $slots['slot_2']);

        $updated = $personalizer->applySlots($template, [
            'slot_1' => 'Tailored for Acme Corp',
            'slot_2' => 'Hi {{first_name}}, we noticed Acme Corp recently launched cloud services.',
        ]);

        $this->assertStringContainsString('<table width="600" style="border:1px solid #eee">', $updated);
        $this->assertStringContainsString('<img src="https://example.com/logo.png" alt="Logo"', $updated);
        $this->assertStringContainsString('<h1 style="color:#111">Tailored for Acme Corp</h1>', $updated);
        $this->assertStringContainsString('<p style="font-size:14px">Hi {{first_name}}, we noticed Acme Corp recently launched cloud services.</p>', $updated);
        $this->assertStringContainsString('{{unsubscribe_url}}', $updated);
    }

    public function test_injects_explicit_ai_placeholders_and_preserves_layout(): void
    {
        $personalizer = new TemplateSlotPersonalizer(new HtmlSanitizer());

        $template = '<table width="600"><tr><td>'
            . '<div class="intro">{{ai_intro}}</div>'
            . '<div class="body">{{ai_body}}</div>'
            . '</td></tr></table>';

        $this->assertTrue($personalizer->hasExplicitPlaceholders($template));

        $updated = $personalizer->injectPlaceholders(
            $template,
            '<p>Saw your recent product release.</p>',
            '<p>We can help scale your QA pipeline.</p>'
        );

        $this->assertStringContainsString('<table width="600">', $updated);
        $this->assertStringContainsString('Saw your recent product release.', $updated);
        $this->assertStringContainsString('We can help scale your QA pipeline.', $updated);
    }
}
