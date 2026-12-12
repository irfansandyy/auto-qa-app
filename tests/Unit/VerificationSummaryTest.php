<?php

namespace Tests\Unit;

use App\Support\VerificationSummary;
use Tests\TestCase;

class VerificationSummaryTest extends TestCase
{
    public function test_separates_final_digest_checks_from_earlier_pre_fix_attempts_and_groups_repeated_file_checks(): void
    {
        $patchFiles = ['src/app/page.tsx' => 'export default function Page() {}'];
        $finalDigest = hash('sha256', json_encode($patchFiles, JSON_THROW_ON_ERROR));

        $summary = VerificationSummary::fromVerification([
            'sandbox_checks' => [
                ['command' => 'npm ci', 'ok' => true, 'digest' => 'baseline', 'summary' => 'next .................. DONE'],
                ['command' => 'npm audit', 'ok' => false, 'digest' => 'baseline', 'summary' => '| Reported at | 2026-11-04T10:45:07+00:00 | | +--------+--------+'],
                ['command' => 'eslint --quiet src/app/page.tsx', 'ok' => true, 'digest' => $finalDigest, 'summary' => 'ok'],
                ['command' => 'eslint --quiet src/components/Nav.tsx', 'ok' => true, 'digest' => $finalDigest, 'summary' => 'ok'],
                ['command' => './mvnw test', 'ok' => true, 'digest' => $finalDigest, 'duration_ms' => 1400, 'summary' => 'Tests run: 12, Failures: 0'],
            ],
        ], $patchFiles);

        $this->assertCount(2, $summary['final']);
        $this->assertCount(2, $summary['earlier']);

        $this->assertSame('eslint --quiet', $summary['final'][0]['command']);
        $this->assertSame('2 files checked', $summary['final'][0]['detail']);
        $this->assertTrue($summary['final'][0]['ok']);

        $this->assertSame('./mvnw test', $summary['final'][1]['command']);
        $this->assertSame('Tests run: 12, Failures: 0', $summary['final'][1]['detail']);
        $this->assertSame('1s', $summary['final'][1]['duration']);

        $this->assertNull($summary['earlier'][0]['detail']);
        $this->assertNull($summary['earlier'][1]['detail']);
    }

    public function test_falls_back_to_latest_outcome_per_command_when_digests_are_absent(): void
    {
        $summary = VerificationSummary::fromVerification([
            'sandbox_checks' => [
                ['command' => 'npm test', 'ok' => false, 'summary' => '1 failed'],
                ['command' => 'npm test', 'ok' => true, 'summary' => '12 passed'],
            ],
        ]);

        $this->assertCount(1, $summary['final']);
        $this->assertSame('npm test', $summary['final'][0]['command']);
        $this->assertTrue($summary['final'][0]['ok']);
        $this->assertSame('12 passed', $summary['final'][0]['detail']);
        $this->assertCount(1, $summary['earlier']);
        $this->assertFalse($summary['earlier'][0]['ok']);
    }
}
