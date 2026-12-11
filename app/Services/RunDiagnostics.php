<?php

namespace App\Services;

use App\Models\Project;
use App\Models\QaRun;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RunDiagnostics
{
    public static function context(QaRun $run): array
    {
        return [
            'diagnostic_id' => $run->diagnostic_id,
            'run_id' => $run->id,
            'project_slug' => $run->project->slug,
            'run_number' => $run->number,
        ];
    }

    public static function event(QaRun $run, string $stage, string $outcome, array $metrics = []): void
    {
        self::write($stage, $outcome, [...self::context($run), ...$metrics]);
    }

    public static function workspace(string $outcome, Project $project): void
    {
        self::write('workspace', $outcome, ['project_slug' => $project->slug]);
    }

    public static function frames(\Throwable $exception): array
    {
        return array_map(fn (array $frame): array => array_intersect_key($frame, array_flip(['class', 'function', 'line'])),
            array_slice($exception->getTrace(), 0, 10));
    }

    /** @param  list<array<string, mixed>>  $attempts */
    public static function persistModelAttempts(int $runId, array $attempts): void
    {
        if ($runId <= 0 || $attempts === []) {
            return;
        }

        $capped = array_slice($attempts, -400);

        try {
            DB::transaction(function () use ($runId, $capped): void {
                $run = QaRun::query()->whereKey($runId)->lockForUpdate()->first();
                if ($run === null || $run->isFinished()) {
                    return;
                }
                $report = is_array($run->report) ? $run->report : [];
                $progress = is_array($report['progress'] ?? null) ? $report['progress'] : [];
                $progress['model_attempts'] = $capped;
                $run->forceFill(['report' => [...$report, 'progress' => $progress]])->save();
            });
        } catch (\Throwable) {
        }
    }

    public static function write(string $stage, string $outcome, array $metrics = []): void
    {
        // Callers provide only known event codes, identifiers, counters, and gate results.
        Log::channel('trace')->info('trace.run', [...array_intersect_key(Context::all(), array_flip(['diagnostic_id', 'run_id', 'project_slug', 'run_number', 'attempt'])), ...$metrics, 'stage' => $stage, 'outcome' => $outcome]);
    }
}
