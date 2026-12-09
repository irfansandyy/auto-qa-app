<?php

namespace App\Services;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RepairPublication
{
    public function __construct(private RepositoryAccess $access) {}

    public function canFixProject(Project $project): bool
    {
        return filled($project->repository_url)
            && in_array($project->repair_policy, ['suggest_only', 'verified_pr'], true);
    }

    public function canPublish(User $user, Project $project, QaRun $run, bool $refresh = false): bool
    {
        return $run->status === 'ready_to_publish'
            && $run->run_mode === QaRun::CHECK_AND_FIX
            && $project->repair_policy === 'verified_pr'
            && $this->canFixProject($project)
            && $project->repository_url === ($run->report['patch_repository'] ?? null)
            && (! $project->base_branch || $project->base_branch === ($run->report['base_branch'] ?? null))
            && (! $project->deployed_sha || $project->deployed_sha === $run->base_sha)
            && is_string($run->base_sha)
            && $run->hasVerifiedPatch($run->base_sha)
            && $this->access->workspaceGrants($user, $project->repository_url, refresh: $refresh)['write']
            && ! $project->runs()->whereKeyNot($run->id)->whereNotIn('status', Dashboard::TERMINAL_STATUSES)->exists();
    }

    public function queue(User $user, int $projectId, int $runId, bool $autoMerge): QaRun
    {
        $run = DB::transaction(function () use ($user, $projectId, $runId, $autoMerge): QaRun {
            $project = Project::query()->where('user_id', $user->id)->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $run = $project->runs()->whereKey($runId)->lockForUpdate()->firstOrFail();
            if (! $this->canPublish($user, $project, $run, refresh: true)) {
                throw ValidationException::withMessages(['publication' => __('qa-workflow.review_publish_unavailable')]);
            }

            $run->update([
                'status' => 'publication_queued',
                'publication_mode' => $autoMerge ? 'auto_merge' : 'draft',
                'finished_at' => null,
            ]);

            return $run;
        });

        ExecuteQaRun::dispatch($run->id);

        return $run;
    }
}
