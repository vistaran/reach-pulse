<?php

namespace Tests\Unit;

use App\Services\Deliverability\DnsHealthService;
use Tests\TestCase;

class DnsHealthServiceTest extends TestCase
{
    public function test_spf_interpretation_ignores_non_text_records_and_flags_duplicates(): void
    {
        $service = new DnsHealthService();

        $valid = $service->interpretSpfTxt([null, 'google-site-verification=abc', 'v=spf1 include:_spf.example.com ~all']);
        $this->assertSame('valid', $valid['status']);
        $this->assertCount(1, $valid['records']);

        $missing = $service->interpretSpfTxt([null, '']);
        $this->assertSame('invalid', $missing['status']);

        $duplicate = $service->interpretSpfTxt([
            'v=spf1 include:_spf.example.com ~all',
            'V=SPF1 ip4:192.0.2.1 -all',
        ]);
        $this->assertSame('warning', $duplicate['status']);
    }

    public function test_dmarc_enforcing_policies_are_case_and_whitespace_insensitive(): void
    {
        $service = new DnsHealthService();

        $this->assertSame('valid', $service->interpretDmarcTxt(['v=DMARC1; p=REJECT'])['status']);
        $this->assertSame('valid', $service->interpretDmarcTxt(['v=DMARC1; p = quarantine'])['status']);
        $this->assertSame('warning', $service->interpretDmarcTxt(['v=DMARC1; p=none; sp=reject'])['status']);
        $this->assertSame('missing', $service->interpretDmarcTxt([null, 'v=spf1 -all'])['status']);
    }
}
