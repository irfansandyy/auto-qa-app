<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\RunTimeEstimator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RunTimeEstimatorTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_estimate_scales_dynamically_with_scope_findings_model_tier_and_history(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['repository_url' => 'https://github.com/demo/app']);

        $smallRun = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECKS_ONLY,
            'review_depth' => 'standard',
            'qa_sectors' => ['ui'],
            'status' => 'queued',
            'started_at' => now(),
        ]);
        $largeFixRun = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECK_AND_FIX,
            'review_depth' => 'extended',
            'qa_sectors' => ['security', 'ui', 'ux', 'performance', 'backend', 'database', 'readability'],
            'status' => 'repairing',
            'started_at' => now(),
        ]);

        $estimator = app(RunTimeEstimator::class);
        $smallEstimate = $estimator->estimate($smallRun, [
            'current_stage' => 'queued',
            'percent' => 8,
            'pages_audited' => 1,
            'files_audited' => 0,
            'findings_count' => 0,
            'feed' => [],
        ]);
        $largeEstimate = $estimator->estimate($largeFixRun, [
            'current_stage' => 'diagnosing_repairing',
            'percent' => 68,
            'pages_audited' => 8,
            'files_audited' => 24,
            'findings_count' => 28,
            'feed' => [
                ['kind' => 'thinking', 'model' => 'gemini-4-hydrogen', 'duration_ms' => 52_000],
            ],
        ]);

        $this->assertGreaterThan($smallEstimate['max_seconds'], $largeEstimate['max_seconds']);
        $this->assertStringContainsString('gemini-4-hydrogen', $largeEstimate['basis']);
        $this->assertStringContainsString('28', $largeEstimate['basis']);
        $this->assertFalse($largeEstimate['deep_analysis']);

        // Record historical finished runs and verify history calibration kicks in.
        QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECKS_ONLY,
            'status' => 'completed',
            'started_at' => now()->subMinutes(15),
            'finished_at' => now()->subMinutes(5),
        ]);
        $calibrated = $estimator->estimate($smallRun, [
            'current_stage' => 'queued',
            'percent' => 8,
            'pages_audited' => 1,
            'files_audited' => 0,
            'findings_count' => 0,
            'feed' => [],
        ]);
        $this->assertGreaterThan($smallEstimate['min_seconds'], $calibrated['min_seconds']);
        $this->assertStringContainsString('prior runs', $calibrated['basis']);
    }

    public function test_deep_analysis_exceeding_initial_range_never_goes_negative_or_pressures_ai(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECKS_ONLY,
            'status' => 'testing',
            'started_at' => now()->subMinutes(20),
        ]);

        $summary = $run->progressSummary();

        $this->assertArrayHasKey('estimate', $summary);
        $this->assertTrue($summary['estimate']['deep_analysis']);
        $this->assertGreaterThan(0, $summary['estimate']['remaining_min_seconds']);
        $this->assertSame(__('ui.run_progress.dynamic_estimate.deep_analysis'), $summary['estimate']['label']);

        // Ensure RunTimeEstimator is strictly UI-only and never referenced by any AI agent prompt/client.
        foreach ([
            app_path('Services/GuidedBrowserReview.php'),
            app_path('Services/NativeRepair.php'),
            app_path('Services/MasterPlanner.php'),
            app_path('Services/ModelClient.php'),
        ] as $file) {
            $this->assertStringNotContainsString('RunTimeEstimator', (string) file_get_contents($file));
            $this->assertStringNotContainsString('estimate_key', (string) file_get_contents($file));
        }
    }
}
