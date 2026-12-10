<?php

namespace App\Services;

use App\Models\Contact;

class TemplateRenderService
{
    public function render(string $content, Contact $contact, ?string $unsubscribeUrl = null): string
    {
        $variables = [
            'first_name' => $contact->first_name ?? '',
            'last_name' => $contact->last_name ?? '',
            'email' => $contact->email ?? '',
            'company' => $contact->company ?? '',
            'job_title' => $contact->job_title ?? '',
            'website' => $contact->website ?? '',
        ];

        // Support {{variable | default: "fallback"}}
        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*(?:\|\s*default:\s*["\']([^"\']*)["\'])?\s*\}\}/',
            function ($matches) use ($variables) {
                $key = $matches[1];
                $fallback = $matches[2] ?? '';
                $val = $variables[$key] ?? '';
                return $val !== '' ? e($val) : e($fallback);
            },
            $content
        );

        if ($unsubscribeUrl) {
            if (str_contains($rendered, '{{unsubscribe_url}}')) {
                $rendered = str_replace('{{unsubscribe_url}}', $unsubscribeUrl, $rendered);
            } else {
                $companyName = config('app.company_name', env('COMPANY_NAME', 'Vistaran Technologies'));
                $companyAddress = config('app.company_address', env('COMPANY_ADDRESS', '123 Business Park'));
                $footer = '<div style="margin-top:32px;padding-top:16px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;text-align:center;">'
                    . '<p>' . e($companyName) . ' &bull; ' . e($companyAddress) . '</p>'
                    . '<p><a href="' . e($unsubscribeUrl) . '" style="color:#4f46e5;text-decoration:underline;">Unsubscribe</a></p>'
                    . '</div>';
                $rendered .= $footer;
            }
        }

        return $rendered;
    }
}
