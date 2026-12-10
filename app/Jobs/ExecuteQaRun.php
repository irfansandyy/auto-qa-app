<?php

namespace App\Jobs;

use App\Models\QaRun;
use App\Services\QaAgent;
use App\Services\RunDiagnostics;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class ExecuteQaRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('autoqa-heavy'))->shared()->releaseAfter(10)->expireAfter(3720)];
    }

    public function handle(QaAgent $agent): void
    {
        $run = QaRun::with('project')->find($this->runId);
        if ($run === null) {
            return;
        }
        $attempt = $this->attempts();
        $startedAt = hrtime(true);
        Context::scope(function () use ($run, $agent, $attempt, $startedAt): void {
            RunDiagnostics::event($run, 'queue', $attempt > 1 ? 'retry' : 'started');
            $agent->run($this->runId);
            RunDiagnostics::event($run, 'queue', $run->refresh()->status, ['duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000)]);
        }, [...RunDiagnostics::context($run), 'attempt' => $attempt]);
    }

    public function failed(?\Throwable $exception): void
    {
        DB::transaction(function (): void {
            $run = QaRun::query()->whereKey($this->runId)->lockForUpdate()->first();
            if ($run === null) {
                return;
            }
            RunDiagnostics::event($run, 'queue', 'worker_failed', ['attempt' => $this->attempts(), 'candidate_retained' => ! empty($run->patch_files)]);
            if ($run->getRawOriginal('target_credentials') !== null) {
                $run->update(['target_credentials' => null]);
            }
            if (in_array($run?->status, ['publication_queued', 'publishing'], true)) {
                $run->update(['status' => $run->pr_url ? 'ready_for_review' : 'ready_to_publish', 'finished_at' => now(),
                    'report' => [...$run->report, 'publication_notice' => __('qa-workflow.publish_interrupted')]]);
            } elseif (in_array($run?->status, ['queued', 'testing', 'diagnosing', 'repairing'], true)) {
                $finishedAt = now();
                $report = is_array($run->report) ? $run->report : [];
                $latestFeed = $report['progress']['feed'] ?? null;
                $attributes = [
                    'status' => 'failed',
                    'error' => 'The background worker stopped or exceeded its time limit. Start a new run after checking the worker.',
                    'finished_at' => $finishedAt,
                ];
                if (is_array($latestFeed) && $latestFeed !== []) {
                    $finishedAtIso = $finishedAt->toIso8601String();
                    $report['agent_feed'] = array_map(
                        static fn (array $entry): array => ($entry['status'] ?? null) === 'running'
                            ? [...$entry, 'status' => 'error', 'finished_at' => $entry['finished_at'] ?? $finishedAtIso]
                            : $entry,
                        array_values(array_filter($latestFeed, 'is_array')),
                    );
                    $attributes['report'] = $report;
                }
                $run->update($attributes);
            }
        });
    }
}
