<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Services\ReportAnalytics;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ReportAnalyticsMetricsTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param  list<string>  $statuses */
    private function runWith(Project $project, array $statuses, string $status = 'completed'): QaRun
    {
        return QaRun::factory()->for($project)->create([
            'status' => $status,
            'report' => ['guided_scenarios' => array_map(fn (string $s): array => ['status' => $s], $statuses)],
        ]);
    }

    public function test_score_counts_only_passed_and_failed_scenarios(): void
    {
        $run = $this->runWith(Project::factory()->create(), ['passed', 'passed', 'failed', 'not_tested', 'blocked']);

        $data = app(ReportAnalytics::class)->forRun($run);

        $this->assertSame(2, $data['passed']);
        $this->assertSame(1, $data['failed']);
        $this->assertSame(2, $data['skipped']);
        $this->assertEquals(66.7, $data['score']);
    }

    public function test_score_is_null_without_scored_scenarios(): void
    {
        $run = $this->runWith(Project::factory()->create(), ['not_tested']);
        $invalid = QaRun::factory()->create(['status' => 'completed', 'report' => ['guided_scenarios' => 'broken']]);

        $this->assertNull(app(ReportAnalytics::class)->forRun($run)['score']);
        $this->assertNull(app(ReportAnalytics::class)->forRun($invalid)['score']);
        $this->assertSame(0, app(ReportAnalytics::class)->forRun($invalid)['skipped']);
    }

    public function test_unknown_severity_is_counted_as_other(): void
    {
        $run = $this->runWith(Project::factory()->create(), []);
        foreach (['CRITICAL', 'High', 'urgent', ''] as $severity) {
            $run->findings()->create(['title' => 'F', 'severity' => $severity, 'status' => 'observed', 'expected' => 'x', 'actual' => 'y']);
        }

        $data = app(ReportAnalytics::class)->forRun($run);

        $this->assertSame(['critical' => 1, 'high' => 1, 'medium' => 0, 'low' => 0, 'other' => 2], $data['severity']);
        $this->assertSame(4, $data['total']);
    }

    public function test_comparison_uses_latest_earlier_reported_run_of_same_project(): void
    {
        $project = Project::factory()->create();
        $this->runWith($project, ['failed']);
        $baseline = $this->runWith($project, ['passed', 'failed']);
        $this->runWith($project, ['passed'], 'failed');
        $this->runWith($project, ['passed'], 'cancelled');
        QaRun::factory()->for($project)->create(['status' => 'completed', 'report' => null]);
        $this->runWith(Project::factory()->create(), ['passed']);
        $current = $this->runWith($project, ['passed', 'passed', 'passed', 'failed']);

        $data = app(ReportAnalytics::class)->forRun($current);

        $this->assertSame($baseline->number, $data['previous']['number']);
        $this->assertEquals(50, $data['previous']['score']);
        $this->assertEquals(25, $data['delta']);
    }

    public function test_later_runs_are_never_used_as_baseline(): void
    {
        $project = Project::factory()->create();
        $first = $this->runWith($project, ['passed']);
        $this->runWith($project, ['failed']);

        $data = app(ReportAnalytics::class)->forRun($first);

        $this->assertNull($data['previous']);
        $this->assertNull($data['delta']);
    }

    public function test_delta_is_null_when_either_score_is_missing(): void
    {
        $project = Project::factory()->create();
        $this->runWith($project, ['not_tested']);
        $current = $this->runWith($project, ['passed']);

        $data = app(ReportAnalytics::class)->forRun($current);

        $this->assertNotNull($data['previous']);
        $this->assertNull($data['delta']);
    }

    public function test_negative_delta_reports_regression(): void
    {
        $project = Project::factory()->create();
        $this->runWith($project, ['passed', 'passed']);
        $current = $this->runWith($project, ['passed', 'failed', 'failed']);

        $this->assertEquals(-66.7, app(ReportAnalytics::class)->forRun($current)['delta']);
    }
}
