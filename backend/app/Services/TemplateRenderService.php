<?php

namespace App\Services;

use App\Models\Contact;

class TemplateRenderService
{
    /**
     * Replace {{field}} and {{field | default: "fallback"}} tokens.
     * HTML mode escapes merge fields. The unsubscribe URL is inserted unescaped
     * only as a URL this app generated.
     */
    public function render(string $content, Contact $contact, ?string $unsubscribeUrl = null, bool $escapeHtml = true): string
    {
        $variables = [
            'first_name' => $contact->first_name ?? '',
            'last_name' => $contact->last_name ?? '',
            'email' => $contact->email ?? '',
            'company' => $contact->company ?? '',
            'job_title' => $contact->job_title ?? '',
            'website' => $contact->website ?? '',
        ];

        if (is_array($contact->custom_fields)) {
            foreach ($contact->custom_fields as $key => $value) {
                if (!is_string($key) || isset($variables[$key]) || !is_scalar($value)) {
                    continue;
                }
                $variables[$key] = (string) $value;
            }
        }

        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*(?:\|\s*default:\s*["\']([^"\']*)["\'])?\s*\}\}/',
            function ($matches) use ($variables, $escapeHtml, $unsubscribeUrl) {
                $key = $matches[1];
                if ($key === 'unsubscribe_url') {
                    return $unsubscribeUrl ?? '';
                }

                $fallback = $matches[2] ?? '';
                $val = $variables[$key] ?? '';
                $chosen = $val !== '' ? $val : $fallback;

                return $escapeHtml ? e($chosen) : $chosen;
            },
            $content
        );

        $rendered ??= $content;

        if ($unsubscribeUrl && !str_contains($content, 'unsubscribe_url')) {
            $companyName = (string) config('ses.company_name', 'Vistaran Technologies');
            $companyAddress = (string) config('ses.company_address', '');

            if ($escapeHtml) {
                $rendered .= '<div style="margin-top:32px;padding-top:16px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;text-align:center;">'
                    . '<p>' . e($companyName) . ' &bull; ' . e($companyAddress) . '</p>'
                    . '<p><a href="' . e($unsubscribeUrl) . '" style="color:#4b5563;text-decoration:underline;">Unsubscribe</a></p>'
                    . '</div>';
            } else {
                $rendered .= "\n\n{$companyName}\n{$companyAddress}\nUnsubscribe: {$unsubscribeUrl}";
            }
        }

        return $rendered;
    }
}
