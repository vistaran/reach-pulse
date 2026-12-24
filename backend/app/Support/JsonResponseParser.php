<?php

namespace App\Support;

use App\Exceptions\AiException;

class JsonResponseParser
{
    public static function parse(string $content): array
    {
        $content = trim($content);
        if (str_starts_with($content, '```')) {
            $content = preg_replace('/^```(?:json)?\s*/i', '', $content) ?? $content;
            $content = preg_replace('/\s*```$/', '', $content) ?? $content;
        }

        $decoded = json_decode(trim($content), true);
        if (!is_array($decoded) && preg_match('/\{.*\}/s', $content, $matches)) {
            $decoded = json_decode($matches[0], true);
        }

        if (!is_array($decoded)) {
            throw new AiException('AI response was not valid JSON.', 'invalid_response', true);
        }

        return $decoded;
    }
}
