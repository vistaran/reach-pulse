<?php

namespace App\Services\Deliverability;

use App\Models\DomainHealthCheck;
use App\Models\SendingDomain;
use Illuminate\Support\Collection;

class DnsHealthService
{
    public function checkDomain(SendingDomain $domain): DomainHealthCheck
    {
        $host = $domain->domain;

        $spf = $this->checkSpf($host);
        $dmarc = $this->checkDmarc($host);
        $mx = $this->checkMx($host);
        $dkim = [
            'status' => $domain->dkim_status,
            'message' => $domain->dkim_status === 'verified'
                ? 'DKIM is verified in AWS SES.'
                : 'DKIM is pending or not verified in AWS SES.',
        ];

        $score = 0;
        if ($spf['status'] === 'valid') $score += 30;
        elseif ($spf['status'] === 'warning') $score += 15;

        if ($domain->dkim_status === 'verified') $score += 30;

        if ($dmarc['status'] === 'valid') $score += 25;
        elseif ($dmarc['status'] === 'warning') $score += 12;

        if ($mx['valid']) $score += 15;

        $domain->update([
            'spf_status' => $spf['status'],
            'dmarc_status' => $dmarc['status'],
            'health_score' => $score,
            'last_checked_at' => now(),
        ]);

        return DomainHealthCheck::create([
            'sending_domain_id' => $domain->id,
            'spf_result' => $spf,
            'dkim_result' => $dkim,
            'dmarc_result' => $dmarc,
            'mx_result' => $mx,
            'blacklist_result' => ['status' => 'not_checked', 'note' => 'DNSBL check requires external resolver'],
            'score' => $score,
            'checked_at' => now(),
        ]);
    }

    protected function checkSpf(string $domain): array
    {
        $records = @dns_get_record($domain, DNS_TXT) ?: [];

        return $this->interpretSpfTxt($this->txtValues($records));
    }

    /**
     * @param  array<int, mixed>  $txtValues
     * @return array{status: string, records: array<int, string>, message: string}
     */
    public function interpretSpfTxt(array $txtValues): array
    {
        $spfRecords = $this->matchingTxt($txtValues, 'v=spf1');

        if ($spfRecords->isEmpty()) {
            return ['status' => 'invalid', 'records' => [], 'message' => 'No SPF record found.'];
        }

        if ($spfRecords->count() > 1) {
            return ['status' => 'warning', 'records' => $spfRecords->all(), 'message' => 'Multiple SPF records detected (RFC violation).'];
        }

        return ['status' => 'valid', 'records' => $spfRecords->all(), 'message' => 'Valid SPF record found.'];
    }

    protected function checkDmarc(string $domain): array
    {
        $records = @dns_get_record("_dmarc.{$domain}", DNS_TXT) ?: [];

        return $this->interpretDmarcTxt($this->txtValues($records), $domain);
    }

    /**
     * @param  array<int, mixed>  $txtValues
     * @return array{status: string, records: array<int, string>, message: string}
     */
    public function interpretDmarcTxt(array $txtValues, ?string $domain = null): array
    {
        $dmarcRecords = $this->matchingTxt($txtValues, 'v=dmarc1');

        if ($dmarcRecords->isEmpty()) {
            $host = $domain ? '_dmarc.'.$domain : '_dmarc';

            return ['status' => 'missing', 'records' => [], 'message' => 'No DMARC record found at '.$host];
        }

        $record = (string) $dmarcRecords->first();
        $hasRejectOrQuarantine = preg_match('/(?:^|;)\s*p\s*=\s*(?:reject|quarantine)\b/i', $record) === 1;

        return [
            'status' => $hasRejectOrQuarantine ? 'valid' : 'warning',
            'records' => $dmarcRecords->all(),
            'message' => $hasRejectOrQuarantine
                ? 'Valid DMARC policy configured.'
                : 'DMARC record found with p=none (monitoring only). Consider p=quarantine or p=reject.',
        ];
    }

    /**
     * @param  array<int, mixed>  $records
     * @return array<int, mixed>
     */
    private function txtValues(array $records): array
    {
        return array_map(
            static fn ($record) => is_array($record) ? ($record['txt'] ?? null) : null,
            $records
        );
    }

    /**
     * @param  array<int, mixed>  $txtValues
     */
    private function matchingTxt(array $txtValues, string $prefix): Collection
    {
        $needle = strtolower($prefix);

        return collect($txtValues)
            ->filter(fn ($txt) => is_string($txt) && str_starts_with(strtolower(trim($txt)), $needle))
            ->map(fn ($txt) => trim($txt))
            ->values();
    }

    protected function checkMx(string $domain): array
    {
        $records = @dns_get_record($domain, DNS_MX) ?: [];
        return [
            'valid' => count($records) > 0,
            'records' => collect($records)->map(fn ($r) => $r['target'] ?? '')->filter()->values()->all(),
        ];
    }
}
