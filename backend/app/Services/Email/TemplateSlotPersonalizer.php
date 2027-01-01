<?php

namespace App\Services\Email;

use App\Support\HtmlSanitizer;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

class TemplateSlotPersonalizer
{
    private const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'blockquote', 'div', 'td', 'th', 'table', 'tr', 'ul', 'ol'];
    private const PRIMARY_TAGS = ['h1', 'h2', 'h3', 'h4', 'p', 'li', 'blockquote'];
    private const MAX_SLOTS = 20;

    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    public function hasExplicitPlaceholders(string $html): bool
    {
        return preg_match('/\{\{\s*(?:ai_body|ai_intro)\s*\}\}/i', $html) === 1;
    }

    public function injectPlaceholders(string $html, ?string $aiIntro, ?string $aiBody): string
    {
        $intro = $this->cleanSlotHtml((string) ($aiIntro ?? $aiBody ?? ''));
        $body = $this->cleanSlotHtml((string) ($aiBody ?? $aiIntro ?? ''));

        $updated = preg_replace('/\{\{\s*ai_intro\s*\}\}/i', $intro, $html) ?? $html;
        $updated = preg_replace('/\{\{\s*ai_body\s*\}\}/i', $body, $updated) ?? $updated;

        return $this->sanitizer->sanitizeEmailTemplate($updated);
    }

    /**
     * Extract editable text slots from an HTML email template while preserving layout.
     *
     * @return array<string, string>
     */
    public function extractSlots(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $dom = $this->loadDom($html);
        $nodes = $this->findEditableNodes($dom);
        $slots = [];

        foreach ($nodes as $index => $node) {
            $key = 'slot_' . ($index + 1);
            $slots[$key] = $this->normalizeWhitespace($this->innerHtml($dom, $node));
        }

        return $slots;
    }

    /**
     * Apply AI-updated slot contents back into the original HTML template without altering layout/styles.
     *
     * @param  array<string, mixed>  $updatedSlots
     */
    public function applySlots(string $html, array $updatedSlots): string
    {
        if (trim($html) === '' || $updatedSlots === []) {
            return $this->sanitizer->sanitizeEmailTemplate($html);
        }

        $dom = $this->loadDom($html);
        $nodes = $this->findEditableNodes($dom);

        foreach ($nodes as $index => $node) {
            $key = 'slot_' . ($index + 1);
            if (!isset($updatedSlots[$key]) || !is_string($updatedSlots[$key])) {
                continue;
            }

            $replacement = trim($updatedSlots[$key]);
            if ($replacement === '') {
                continue;
            }

            $clean = $this->cleanSlotHtml($replacement);
            if ($clean === '') {
                continue;
            }

            // Avoid nesting <p> inside <p>, <h1>..<h4>, <li>, etc.
            if (in_array(strtolower($node->nodeName), ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'a', 'span'], true)) {
                $clean = preg_replace('/^\s*<p\b[^>]*>(.*)<\/p>\s*$/is', '$1', $clean) ?? $clean;
            }

            $this->replaceInnerHtml($dom, $node, $clean);
        }

        return $this->sanitizer->sanitizeEmailTemplate($this->exportHtml($dom));
    }

    private function cleanSlotHtml(string $html): string
    {
        $sanitized = $this->sanitizer->sanitize($html);
        if ($sanitized !== '') {
            return $sanitized;
        }

        return htmlspecialchars(trim(strip_tags($html)), ENT_QUOTES, 'UTF-8');
    }

    private function loadDom(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
            . $html
            . '</body></html>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function findEditableNodes(DOMDocument $dom): array
    {
        $xpath = new DOMXPath($dom);
        $body = $xpath->query('//body')->item(0);
        if (!$body) {
            return [];
        }

        $candidates = $xpath->query('.//*', $body);
        if (!$candidates) {
            return [];
        }

        $selected = [];
        foreach ($candidates as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->nodeName);
            if (in_array($tag, ['script', 'style', 'img', 'br', 'hr'], true)) {
                continue;
            }

            $isPrimary = in_array($tag, self::PRIMARY_TAGS, true);
            $isLeafContainer = in_array($tag, ['td', 'th', 'div'], true) && !$this->hasChildBlockElement($node);

            if (!$isPrimary && !$isLeafContainer) {
                continue;
            }

            // Skip if an ancestor was already selected
            if ($this->hasSelectedAncestor($node, $selected)) {
                continue;
            }

            $text = $this->normalizeWhitespace($node->textContent ?? '');
            if ($text === '' || mb_strlen($text) < 2) {
                continue;
            }

            // Preserve unsubscribe blocks untouched
            if (str_contains($text, 'unsubscribe_url') || preg_match('/\bunsubscribe\b/i', $text)) {
                continue;
            }

            $selected[] = $node;
            if (count($selected) >= self::MAX_SLOTS) {
                break;
            }
        }

        return $selected;
    }

    private function hasChildBlockElement(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if (in_array(strtolower($child->nodeName), self::BLOCK_TAGS, true)) {
                return true;
            }
            if ($this->hasChildBlockElement($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, DOMElement>  $selected
     */
    private function hasSelectedAncestor(DOMElement $node, array $selected): bool
    {
        $parent = $node->parentNode;
        while ($parent instanceof DOMElement) {
            if (in_array($parent, $selected, true)) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }

    private function innerHtml(DOMDocument $dom, DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $dom->saveHTML($child);
        }

        return $html;
    }

    private function replaceInnerHtml(DOMDocument $dom, DOMElement $node, string $html): void
    {
        while ($node->firstChild) {
            $node->removeChild($node->firstChild);
        }

        $fragmentDom = $this->loadDom($html);
        $fragmentBody = $fragmentDom->getElementsByTagName('body')->item(0);
        if (!$fragmentBody) {
            return;
        }

        foreach ($fragmentBody->childNodes as $child) {
            $imported = $dom->importNode($child, true);
            $node->appendChild($imported);
        }
    }

    private function exportHtml(DOMDocument $dom): string
    {
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        $styles = '';
        $head = $dom->getElementsByTagName('head')->item(0);
        if ($head) {
            foreach ($head->getElementsByTagName('style') as $styleNode) {
                $styles .= $dom->saveHTML($styleNode) . "\n";
            }
        }

        return trim($styles . $this->innerHtml($dom, $body));
    }

    private function normalizeWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
