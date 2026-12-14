<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Services\RunDiagnostics;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RunDiagnosticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_context_contains_only_run_identifiers(): void
    {
        $project = Project::factory()->create(['name' => 'Toko Nusantara']);
        $run = QaRun::factory()->for($project)->create();

        $this->assertStringStartsWith('toko-nusantara-p', $project->slug);
        $this->assertSame([
            'diagnostic_id' => $run->diagnostic_id,
            'run_id' => $run->id,
            'project_slug' => $project->slug,
            'run_number' => $run->number,
        ], RunDiagnostics::context($run));
    }

    public function test_frames_keep_only_class_function_and_line(): void
    {
        $exception = $this->nestedException(15);

        $frames = RunDiagnostics::frames($exception);

        $this->assertCount(10, $frames);
        foreach ($frames as $frame) {
            $this->assertSame([], array_diff(array_keys($frame), ['class', 'function', 'line']));
            $this->assertArrayNotHasKey('args', $frame);
            $this->assertArrayNotHasKey('file', $frame);
        }
    }

    public function test_write_logs_stage_and_outcome_with_allowed_context_only(): void
    {
        Context::add('run_id', 42);
        Context::add('secret_token', 'must-not-be-logged');
        $logged = null;
        Log::shouldReceive('channel')->once()->with('trace')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $data) use (&$logged): bool {
            $logged = [$message, $data];

            return true;
        });

        RunDiagnostics::write('browser', 'passed', ['pages' => 3]);

        $this->assertSame('trace.run', $logged[0]);
        $this->assertSame(['run_id' => 42, 'pages' => 3, 'stage' => 'browser', 'outcome' => 'passed'], $logged[1]);
    }

    public function test_event_adds_run_context_to_metrics(): void
    {
        $run = QaRun::factory()->create();
        $logged = null;
        Log::shouldReceive('channel')->once()->with('trace')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $data) use (&$logged): bool {
            $logged = $data;

            return true;
        });

        RunDiagnostics::event($run, 'model', 'retry', ['attempt' => 2]);

        $this->assertSame($run->id, $logged['run_id']);
        $this->assertSame($run->diagnostic_id, $logged['diagnostic_id']);
        $this->assertSame(2, $logged['attempt']);
        $this->assertSame('model', $logged['stage']);
        $this->assertSame('retry', $logged['outcome']);
    }

    public function test_workspace_logs_project_slug(): void
    {
        $project = Project::factory()->create();
        $logged = null;
        Log::shouldReceive('channel')->once()->with('trace')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $data) use (&$logged): bool {
            $logged = $data;

            return true;
        });

        RunDiagnostics::workspace('ready', $project);

        $this->assertSame(['project_slug' => $project->slug, 'stage' => 'workspace', 'outcome' => 'ready'], $logged);
    }

    public function test_persist_model_attempts_stores_last_400_attempts_in_progress(): void
    {
        $run = QaRun::factory()->create([
            'status' => 'running',
            'report' => ['summary' => 'kept', 'progress' => ['stage' => 'browser']],
        ]);
        $attempts = array_map(fn (int $i): array => ['n' => $i], range(1, 450));

        RunDiagnostics::persistModelAttempts($run->id, $attempts);

        $report = $run->fresh()->report;
        $this->assertSame('kept', $report['summary']);
        $this->assertSame('browser', $report['progress']['stage']);
        $this->assertCount(400, $report['progress']['model_attempts']);
        $this->assertSame(['n' => 51], $report['progress']['model_attempts'][0]);
        $this->assertSame(['n' => 450], $report['progress']['model_attempts'][399]);
    }

    public function test_persist_model_attempts_leaves_finished_runs_untouched(): void
    {
        $run = QaRun::factory()->create(['status' => 'completed', 'report' => ['summary' => 'final']]);

        RunDiagnostics::persistModelAttempts($run->id, [['n' => 1]]);

        $this->assertSame(['summary' => 'final'], $run->fresh()->report);
    }

    public function test_persist_model_attempts_ignores_empty_input_and_invalid_ids(): void
    {
        $run = QaRun::factory()->create(['status' => 'running', 'report' => null]);

        RunDiagnostics::persistModelAttempts($run->id, []);
        RunDiagnostics::persistModelAttempts(0, [['n' => 1]]);
        RunDiagnostics::persistModelAttempts(999999, [['n' => 1]]);

        $this->assertNull($run->fresh()->report);
    }

    private function nestedException(int $depth): \RuntimeException
    {
        if ($depth === 0) {
            return new \RuntimeException('deep');
        }

        return $this->nestedException($depth - 1);
    }
}
