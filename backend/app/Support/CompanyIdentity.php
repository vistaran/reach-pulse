<?php

namespace App\Support;

use App\Exceptions\AiException;
use App\Models\Contact;
use Illuminate\Support\Str;

class CompanyIdentity
{
    private const GENERIC_DOMAINS = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.in', 'yahoo.co.uk',
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com',
        'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'yandex.com', 'zoho.com',
        'mail.com', 'pm.me', 'fastmail.com',
    ];

    public static function emailDomain(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        if (!str_contains($email, '@')) {
            return null;
        }

        $domain = substr($email, strrpos($email, '@') + 1);
        $domain = preg_replace('/^www\./', '', $domain) ?: '';

        return $domain !== '' ? $domain : null;
    }

    public static function isGenericDomain(?string $domain): bool
    {
        $domain = strtolower(trim((string) $domain));

        return $domain === '' || in_array($domain, self::GENERIC_DOMAINS, true);
    }

    public static function hasResearchIdentity(Contact $contact): bool
    {
        if (trim((string) $contact->company) !== '') {
            return true;
        }

        if (self::publicWebsite($contact->website) !== null) {
            return true;
        }

        $domain = self::emailDomain($contact->email);

        return $domain !== null && !self::isGenericDomain($domain);
    }

    public static function cacheKey(Contact $contact): string
    {
        $website = self::publicWebsite($contact->website);
        if ($website !== null) {
            return 'domain:' . self::domainFromUrl($website);
        }

        $emailDomain = self::emailDomain($contact->email);
        if ($emailDomain && !self::isGenericDomain($emailDomain)) {
            return 'domain:' . $emailDomain;
        }

        $name = self::normalizeName($contact->company);
        if ($name !== '') {
            return 'name:' . $name;
        }

        return 'contact:' . $contact->id;
    }

    public static function displayName(Contact $contact): string
    {
        $company = trim((string) $contact->company);
        if ($company !== '') {
            return $company;
        }

        $domain = self::domainFromUrl(self::publicWebsite($contact->website) ?? '');
        if ($domain === '') {
            $emailDomain = self::emailDomain($contact->email);
            $domain = ($emailDomain && !self::isGenericDomain($emailDomain)) ? $emailDomain : '';
        }

        if ($domain === '') {
            return '';
        }

        $label = explode('.', $domain)[0] ?? $domain;

        return Str::headline(str_replace(['-', '_'], ' ', $label));
    }

    public static function websiteFor(Contact $contact): ?string
    {
        $explicit = self::publicWebsite($contact->website);
        if ($explicit !== null) {
            return $explicit;
        }

        $emailDomain = self::emailDomain($contact->email);
        if ($emailDomain && !self::isGenericDomain($emailDomain)) {
            try {
                return UrlSafety::normalize('https://' . $emailDomain);
            } catch (AiException) {
                return null;
            }
        }

        return null;
    }

    public static function publicWebsite(?string $website): ?string
    {
        $website = trim((string) $website);
        if ($website === '') {
            return null;
        }

        try {
            $normalized = UrlSafety::normalize($website);
        } catch (AiException) {
            return null;
        }

        $host = parse_url($normalized, PHP_URL_HOST);
        if (!is_string($host) || self::isGenericDomain($host)) {
            return null;
        }

        return $normalized;
    }

    public static function domainFromUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?: '';

        return $host;
    }

    public static function normalizeName(?string $name): string
    {
        $name = strtolower(trim((string) $name));
        $name = preg_replace('/[^a-z0-9]+/', '-', $name) ?: '';

        return trim($name, '-');
    }
}
