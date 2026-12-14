<?php

namespace Tests\Feature;

use App\Models\Finding;
use App\Models\QaRun;
use App\Services\RunReport;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RunReportMarkdownTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_report_without_findings_or_summary_uses_fallback_text(): void
    {
        $run = QaRun::factory()->create(['status' => 'queued']);

        $markdown = (new RunReport)->markdown($run);

        $this->assertStringStartsWith('# Laporan QA: run #'.$run->number."\n", $markdown);
        $this->assertStringContainsString("- Status: queued\n", $markdown);
        $this->assertStringContainsString("## Ringkasan\n\nBelum ada ringkasan.\n", $markdown);
        $this->assertStringContainsString('## Temuan (0)', $markdown);
        $this->assertStringNotContainsString('Pull request:', $markdown);
        $this->assertStringEndsWith("\n", $markdown);
    }

    public function test_report_includes_goal_and_expected_behavior(): void
    {
        $run = QaRun::factory()->create([
            'goal' => 'Cari produk yang tidak ada.',
            'expected_behavior' => 'Muncul pesan produk tidak ditemukan.',
        ]);

        $markdown = (new RunReport)->markdown($run);

        $this->assertStringContainsString('- Tujuan: Cari produk yang tidak ada.', $markdown);
        $this->assertStringContainsString('- Perilaku yang diharapkan: Muncul pesan produk tidak ditemukan.', $markdown);
    }

    public function test_report_lists_every_finding_with_its_details(): void
    {
        $run = QaRun::factory()->create(['report' => ['summary' => 'Dua masalah.']]);
        foreach ([['high', 'Checkout error'], ['low', 'Typo di footer']] as [$severity, $title]) {
            Finding::query()->create([
                'run_id' => $run->id,
                'severity' => $severity,
                'title' => $title,
                'status' => 'open',
                'expected' => 'Expected '.$title,
                'actual' => 'Actual '.$title,
            ]);
        }

        $markdown = (new RunReport)->markdown($run);

        $this->assertStringContainsString('## Temuan (2)', $markdown);
        $this->assertStringContainsString('### [high] Checkout error', $markdown);
        $this->assertStringContainsString('### [low] Typo di footer', $markdown);
        $this->assertStringContainsString('- Diharapkan: Expected Checkout error', $markdown);
        $this->assertStringContainsString('- Kenyataan: Actual Typo di footer', $markdown);
        $this->assertStringContainsString("Dua masalah.\n", $markdown);
    }

    public function test_report_appends_pull_request_link_when_present(): void
    {
        $run = QaRun::factory()->create(['pr_url' => 'https://github.com/demo/app/pull/7']);

        $markdown = (new RunReport)->markdown($run);

        $this->assertStringEndsWith("Pull request: https://github.com/demo/app/pull/7\n", $markdown);
    }

    public function test_report_ignores_non_string_summary(): void
    {
        $run = QaRun::factory()->create(['report' => ['summary' => ['unexpected' => 'shape']]]);

        $this->assertStringContainsString('Belum ada ringkasan.', (new RunReport)->markdown($run));
    }

    public function test_website_text_cannot_inject_headings_or_html(): void
    {
        $run = QaRun::factory()->create(['report' => ['summary' => "Baris satu\n# Heading palsu\n<script>alert(1)</script>"]]);
        Finding::query()->create([
            'run_id' => $run->id,
            'severity' => 'medium',
            'title' => "<img src=x onerror=alert(1)>\n## Palsu",
            'expected' => '  spasi   berlebih  ',
            'actual' => "baris\n\nbaru",
        ]);

        $markdown = (new RunReport)->markdown($run);

        $this->assertStringNotContainsString('<script>', $markdown);
        $this->assertStringNotContainsString('<img', $markdown);
        $this->assertStringContainsString('Baris satu # Heading palsu &lt;script>alert(1)&lt;/script>', $markdown);
        $this->assertStringContainsString('### [medium] &lt;img src=x onerror=alert(1)> ## Palsu', $markdown);
        $this->assertStringContainsString('- Diharapkan: spasi berlebih', $markdown);
        $this->assertStringContainsString('- Kenyataan: baris baru', $markdown);
        $this->assertDoesNotMatchRegularExpression('/^#+ Heading palsu/m', $markdown);
    }
}
