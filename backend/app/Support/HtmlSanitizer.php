<?php

namespace App\Support;

class HtmlSanitizer
{
    public function sanitize(string $html): string
    {
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html) ?? $html;
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html) ?? $html;
        $html = strip_tags($html, '<p><br><a><strong><em><b><i><ul><ol><li><h1><h2><h3><blockquote><div><span>');
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace('/\s(?:href|src)\s*=\s*("|\')\s*javascript:[^"\']*\1/i', '', $html) ?? $html;
        $html = preg_replace_callback('/style\s*=\s*("|\')(.*?)\1/i', function (array $matches) {
            $style = $matches[2];
            if (preg_match('/expression|javascript|@import|behavior|-moz-binding|url\s*\(\s*[\'"]?\s*data:/i', $style)) {
                return '';
            }

            return 'style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"';
        }, $html) ?? $html;

        $html = preg_replace_callback('/<a\b([^>]*)>/i', function (array $matches) {
            $attrs = $matches[1];
            if (!preg_match('/href\s*=\s*("|\')(.*?)\1/i', $attrs, $href)) {
                return '<a>';
            }

            $url = trim(html_entity_decode($href[2], ENT_QUOTES, 'UTF-8'));
            if (!preg_match('/^(https?:\/\/|mailto:)/i', $url)) {
                return '<a>';
            }

            $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

            return '<a href="' . $safe . '" target="_blank" rel="noopener noreferrer">';
        }, $html) ?? $html;

        $text = trim(html_entity_decode(strip_tags($html)));
        if ($text === '') {
            return '';
        }

        return trim($html);
    }

    /**
     * Sanitize an HTML email template (preserving email layout tables, inline styles, and safe tags).
     */
    public function sanitizeEmailTemplate(string $html): string
    {
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html) ?? $html;
        $html = preg_replace('/<(iframe|object|embed|form|input|button|textarea|select)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
        $html = preg_replace('/<(iframe|object|embed|input)\b[^>]*\/?>/is', '', $html) ?? $html;
        $html = preg_replace_callback('/<style\b[^>]*>(.*?)<\/style>/is', function (array $matches) {
            $cleanCss = $this->sanitizeCss($matches[1]);

            return $cleanCss !== '' ? '<style>' . $cleanCss . '</style>' : '';
        }, $html) ?? $html;

        $allowedTags = '<style><table><thead><tbody><tfoot><tr><td><th><p><br><hr><a><strong><em><b><i><u><ul><ol><li><h1><h2><h3><h4><blockquote><div><span><img>';
        $html = strip_tags($html, $allowedTags);
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace('/\s(?:href|src|background)\s*=\s*("|\')\s*(?:javascript|vbscript):[^"\']*\1/i', '', $html) ?? $html;
        $html = preg_replace_callback('/style\s*=\s*("|\')(.*?)\1/i', function (array $matches) {
            $style = $matches[2];
            if (preg_match('/expression|javascript:|vbscript:|@import|behavior|-moz-binding|url\s*\(\s*[\'"]?\s*data:/i', $style)) {
                return '';
            }

            return 'style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"';
        }, $html) ?? $html;

        $html = preg_replace_callback('/<a\b([^>]*)>/i', function (array $matches) {
            $attrs = $matches[1];
            if (preg_match('/href\s*=\s*("|\')(.*?)\1/i', $attrs, $href)) {
                $url = $this->decodeMergeTokenUrl(trim(html_entity_decode($href[2], ENT_QUOTES, 'UTF-8')));
                $isSafeUrl = preg_match('/^(https?:\/\/|mailto:|#|\{\{)/i', $url) === 1;
                if (!$isSafeUrl) {
                    $attrs = preg_replace('/\shref\s*=\s*("|\')(.*?)\1/i', '', $attrs) ?? $attrs;
                } else {
                    $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
                    $attrs = preg_replace('/href\s*=\s*("|\')(.*?)\1/i', 'href="' . $safe . '"', $attrs, 1) ?? $attrs;
                }
            }

            return '<a' . $attrs . '>';
        }, $html) ?? $html;

        return trim($html);
    }

    /**
     * DOM exporters often percent-encode merge tokens in hrefs.
     * Restore those tokens so unsubscribe and personalization links survive sanitizing.
     */
    private function decodeMergeTokenUrl(string $url): string
    {
        if (!preg_match('/%7B|%7D/i', $url)) {
            return $url;
        }

        $decoded = rawurldecode($url);

        return preg_match('/\{\{\s*[a-zA-Z0-9_]+/', $decoded) ? $decoded : $url;
    }

    public function sanitizeCss(string $css): string
    {
        $css = preg_replace('/\/\*.*?\*\//s', '', $css) ?? $css;
        $css = preg_replace('/@import\b[^;]*;?/i', '', $css) ?? $css;
        $css = preg_replace('/expression\s*\([^)]*\)/i', '', $css) ?? $css;
        $css = preg_replace('/(?:javascript|vbscript)\s*:[^;}]*/i', '', $css) ?? $css;
        $css = preg_replace('/behavior\s*:[^;}]*/i', '', $css) ?? $css;
        $css = preg_replace('/-moz-binding\s*:[^;}]*/i', '', $css) ?? $css;
        $css = str_ireplace(['</style', '<script'], '', $css);

        return trim($css);
    }

    /**
     * @return array<int, string>
     */
    public function unknownMergeTokens(string $content, array $allowed): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)/', $content, $matches);
        $unknown = [];
        foreach ($matches[1] as $token) {
            if (!in_array($token, $allowed, true)) {
                $unknown[] = $token;
            }
        }

        return array_values(array_unique($unknown));
    }
}
