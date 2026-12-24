<?php

namespace App\Services\Email;

use App\Exceptions\AiException;
use App\Services\Ai\AIProviderManager;
use App\Services\Ai\AiConfig;
use App\Services\Ai\PromptVersions;
use App\Support\HtmlSanitizer;

class AiTemplateGeneratorService
{
    public function __construct(
        private readonly AIProviderManager $ai,
        private readonly AiConfig $config,
        private readonly HtmlSanitizer $sanitizer
    ) {}

    /**
     * Generate or refine an email template structured specifically for GrapesJS
     * (`grapesjs` + `grapesjs-preset-newsletter`) so users can easily edit blocks,
     * text, buttons, and styles inside the visual editor.
     *
     * @return array{
     *     name: string,
     *     subject: string,
     *     category: string,
     *     html: string,
     *     css: string,
     *     full_html: string,
     *     plain_text: string,
     *     provider: string,
     *     model: string
     * }
     */
    public function generate(
        string $prompt,
        ?string $tone = null,
        ?string $category = null,
        ?string $existingHtml = null,
        ?string $provider = null,
        ?string $model = null
    ): array {
        $result = $this->ai->complete(
            role: 'template',
            system: $this->system(),
            user: $this->user($prompt, $tone, $category, $existingHtml),
            promptVersion: PromptVersions::TEMPLATE,
            generationJobId: null,
            campaignId: null,
            contactId: null,
            providerOverride: $provider,
            modelOverride: $model
        );

        $parsed = $result['data'];
        $rawHtml = (string) ($parsed['html'] ?? '');
        $rawCss = (string) ($parsed['css'] ?? '');

        $html = $this->sanitizer->sanitizeEmailTemplate($rawHtml);
        $css = $this->sanitizer->sanitizeCss($rawCss);

        // Strip accidental <html>, <head>, or <body> wrappers so GrapesJS imports cleanly into the canvas.
        $html = preg_replace('/<\/?(?:html|head|body)\b[^>]*>/i', '', $html) ?? $html;
        $html = trim($html);

        if ($html === '') {
            throw new AiException('The AI response did not include usable template HTML.', 'invalid_response', true);
        }

        $name = trim(strip_tags((string) ($parsed['name'] ?? 'AI Generated Template')));
        $subject = trim(strip_tags((string) ($parsed['subject'] ?? '')));
        $resolvedCategory = trim(strip_tags((string) ($parsed['category'] ?? $category ?? 'outreach'))) ?: 'outreach';
        $plainText = trim((string) ($parsed['plain_text'] ?? ''));

        $fullHtml = $css !== '' ? "<style>{$css}</style>\n{$html}" : $html;

        return [
            'name' => mb_substr($name !== '' ? $name : 'AI Generated Template', 0, 255),
            'subject' => mb_substr($subject, 0, 255),
            'category' => mb_substr($resolvedCategory, 0, 100),
            'html' => $html,
            'css' => $css,
            'full_html' => $fullHtml,
            'plain_text' => $plainText,
            'provider' => $result['provider'],
            'model' => $result['model'],
        ];
    }

    private function system(): string
    {
        return <<<'PROMPT'
You are an expert email template designer generating templates for a web app that uses GrapesJS (`grapesjs` v0.23) with `grapesjs-preset-newsletter` as the visual drag-and-drop email builder.

Return a single valid JSON object and nothing else.
JSON keys: "name", "subject", "category", "html", "css", "plain_text".

CRITICAL RULES FOR GRAPESJS (`grapesjs-preset-newsletter`) COMPATIBILITY & EASY EDITING:
1. Build a responsive email layout using nested HTML <table> elements (`cellpadding="0" cellspacing="0"`), NOT CSS flexbox or CSS grid.
   - Outer wrapper table: `class="email-wrapper"` (`width="100%"`).
   - Inner centered container table: `class="email-container"` (`width="600"`).
2. Break the email into separate modular `<tr><td>...</td></tr>` sections (e.g., header, hero/heading, body copy, highlight/callout box, CTA button, signature, footer) so the user can select, move, style, or delete any section independently in GrapesJS.
3. Wrap EVERY piece of text inside semantic `<p>`, `<h1>`, `<h2>`, `<h3>`, `<blockquote>`, or `<ul><li>...</li></ul>` elements (never place raw loose text directly inside `<td>`). Inside text tags, only use inline formatting (`<strong>`, `<em>`, `<b>`, `<i>`, `<u>`, `<span>`, `<a>`, `<br>`) so GrapesJS detects every paragraph and heading as an editable `text` component (double-click to type/edit).
4. Format CTA buttons as `<a class="button" href="{{website | default: \"https://vistaran.com\"}}">Button Text</a>` inside a `<p>` or `<td>` so GrapesJS detects them as editable `link` components with Style Manager support.
5. Format dividers as `<table style="width:100%;margin-top:10px;margin-bottom:10px;"><tr><td class="divider"></td></tr></table>`.
6. Put reusable styling in the `"css"` field using simple class selectors (e.g. `.email-wrapper`, `.email-container`, `.header`, `.content`, `.heading`, `.paragraph`, `.callout`, `.button`, `.divider`, `.footer`) and ONLY email-safe CSS properties supported by `grapesjs-preset-newsletter` Style Manager: `background-color`, `color`, `font-family`, `font-size`, `font-weight`, `letter-spacing`, `line-height`, `text-align`, `text-decoration`, `font-style`, `vertical-align`, `width`, `max-width`, `min-height`, `height`, `margin`, `padding`, `border`, `border-radius`, `border-collapse`. Do NOT use `@import`, `position`, `display:flex`, `display:grid`, or `<script>`.
7. Do NOT include `<html>`, `<head>`, `<body>`, or `<style>` tags inside `"html"` — keep HTML in `"html"` and CSS rules in `"css"`.
8. Support the app's merge variables naturally where appropriate: `{{first_name | default: "there"}}`, `{{last_name}}`, `{{company | default: "your team"}}`, `{{job_title}}`, `{{website | default: "https://vistaran.com"}}`, and include an unsubscribe link `<a href="{{unsubscribe_url}}">Unsubscribe</a>` in the footer.
9. If `existing_html` is provided, modify/refine that template according to the user's prompt while keeping the clean modular GrapesJS newsletter structure.
10. Keep `"category"` concise (e.g., `outreach`, `follow-up`, `marketing`, `onboarding`, `newsletter`, or `general`).
PROMPT;
    }

    private function user(string $prompt, ?string $tone, ?string $category, ?string $existingHtml): string
    {
        $payload = [
            'prompt' => trim($prompt),
            'tone' => $tone ?: 'professional',
            'category' => $category ?: null,
            'our_company' => [
                'name' => $this->config->get('company_name'),
                'description' => $this->config->get('company_description'),
                'products_and_services' => $this->config->get('products_and_services'),
                'value_proposition' => $this->config->get('value_proposition'),
            ],
            'target_editor_package' => 'grapesjs + grapesjs-preset-newsletter',
            'available_merge_variables' => [
                '{{first_name | default: "there"}}',
                '{{last_name}}',
                '{{email}}',
                '{{company | default: "your team"}}',
                '{{job_title}}',
                '{{website}}',
                '{{unsubscribe_url}}',
            ],
        ];

        if ($existingHtml !== null && trim($existingHtml) !== '') {
            $payload['existing_html'] = mb_substr(trim($existingHtml), 0, 20000);
        }

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}';
    }
}
