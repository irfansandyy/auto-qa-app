<?php

namespace App\Jobs;

use App\Models\QaRun;
use App\Services\QaAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;

class ExecuteQaRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('autoqa-heavy'))->shared()->releaseAfter(10)->expireAfter(1860)];
    }

    public function handle(QaAgent $agent): void
    {
        $agent->run($this->runId);
    }

    public function failed(?\Throwable $exception): void
    {
        DB::transaction(function (): void {
            $run = QaRun::query()->whereKey($this->runId)->lockForUpdate()->first();
            if ($run?->getRawOriginal('target_credentials') !== null) {
                $run->update(['target_credentials' => null]);
            }
            if (in_array($run?->status, ['publication_queued', 'publishing'], true)) {
                $run->update(['status' => $run->pr_url ? 'ready_for_review' : 'ready_to_publish', 'finished_at' => now(),
                    'report' => [...$run->report, 'publication_notice' => __('qa-workflow.publish_interrupted')]]);
            } elseif (in_array($run?->status, ['queued', 'testing', 'diagnosing', 'repairing'], true)) {
                $run->update(['status' => 'failed', 'error' => 'The background worker stopped or exceeded its time limit. Start a new run after checking the worker.', 'finished_at' => now()]);
            }
        });
    }
}
