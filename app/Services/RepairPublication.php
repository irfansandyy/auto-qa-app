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
    public const PUBLISHABLE_STATUSES = [
        'ready_to_publish',
        'suggestion_ready',
        'verification_failed',
    ];

    public function __construct(private RepositoryAccess $access) {}

    public function canFixProject(Project $project): bool
    {
        return filled($project->repository_url)
            && in_array($project->repair_policy, ['suggest_only', 'verified_pr'], true);
    }

    /**
     * Evaluate whether a run's proposed changes can be published to a GitHub pull request
     * and explain clearly why if any prerequisite is missing.
     *
     * @return array{
     *     can_publish: bool,
     *     verified: bool,
     *     six_gate_verified: bool,
     *     sandbox_verified: bool,
     *     needs_confirmation: bool,
     *     has_pr: bool,
     *     needs_write_access: bool,
     *     has_active_run: bool,
     *     reason: ?string,
     * }
     */
    public function availability(User $user, Project $project, QaRun $run, bool $refresh = false): array
    {
        $hasPr = filled($run->pr_url);
        $hasPatch = is_array($run->patch_files) && $run->patch_files !== [];
        $hasBaseSha = is_string($run->base_sha) && preg_match('/\A[a-f0-9]{40}\z/iD', $run->base_sha) === 1;
        $sixGateVerified = $hasBaseSha && $run->hasVerifiedPatch($run->base_sha);
        $sandboxVerified = $hasBaseSha && $run->hasSandboxVerifiedPatch($run->base_sha);
        $verified = $sixGateVerified || $sandboxVerified;

        $base = [
            'can_publish' => false,
            'verified' => $verified,
            'six_gate_verified' => $sixGateVerified,
            'sandbox_verified' => $sandboxVerified,
            'needs_confirmation' => ! $sixGateVerified,
            'has_pr' => $hasPr,
            'needs_write_access' => false,
            'has_active_run' => false,
            'reason' => null,
        ];

        if ($hasPr) {
            return [...$base, 'reason' => 'already_published'];
        }
        if (! $hasPatch || ! $hasBaseSha) {
            return [...$base, 'reason' => 'no_patch'];
        }
        if (! in_array($run->status, self::PUBLISHABLE_STATUSES, true)) {
            return [...$base, 'reason' => 'status_not_publishable'];
        }
        if (! filled($project->repository_url)) {
            return [...$base, 'reason' => 'no_repository'];
        }
        $patchRepo = $run->report['patch_repository'] ?? null;
        if (is_string($patchRepo) && $patchRepo !== '' && $patchRepo !== $project->repository_url) {
            return [...$base, 'reason' => 'repository_changed'];
        }
        if (filled($project->base_branch) && is_string($run->report['base_branch'] ?? null)
            && $project->base_branch !== $run->report['base_branch']) {
            return [...$base, 'reason' => 'branch_mismatch'];
        }
        if (filled($project->deployed_sha) && $project->deployed_sha !== $run->base_sha) {
            return [...$base, 'reason' => 'commit_mismatch'];
        }

        $hasActiveRun = $project->runs()->whereKeyNot($run->id)->whereNotIn('status', Dashboard::TERMINAL_STATUSES)->exists();
        if ($hasActiveRun) {
            return [...$base, 'has_active_run' => true, 'reason' => 'active_run'];
        }

        $grants = $this->access->workspaceGrants($user, $project->repository_url, refresh: $refresh);
        if (! ($grants['write'] ?? false)) {
            return [...$base, 'needs_write_access' => true, 'reason' => 'write_access_required'];
        }

        return [...$base, 'can_publish' => true, 'reason' => null];
    }

    public function canPublish(User $user, Project $project, QaRun $run, bool $refresh = false): bool
    {
        return $this->availability($user, $project, $run, $refresh)['can_publish'];
    }

    /**
     * Queue pull request creation (draft, ready PR, or automatic pull/merge) for operator-confirmed changes.
     *
     * @param  list<string>|null  $selectedFiles
     */
    public function queue(
        User $user,
        int $projectId,
        int $runId,
        bool $autoMerge,
        ?array $selectedFiles = null,
        bool $asDraft = true,
    ): QaRun {
        $run = DB::transaction(function () use ($user, $projectId, $runId, $autoMerge, $selectedFiles, $asDraft): QaRun {
            $project = Project::query()->where('user_id', $user->id)->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $run = $project->runs()->whereKey($runId)->lockForUpdate()->firstOrFail();
            if (! $this->canPublish($user, $project, $run, refresh: true)) {
                throw ValidationException::withMessages(['publication' => __('qa-workflow.review_publish_unavailable')]);
            }

            $availablePaths = array_keys(is_array($run->patch_files) ? $run->patch_files : []);
            $filteredSelection = null;
            if ($selectedFiles !== null) {
                $filteredSelection = array_values(array_intersect($availablePaths, array_filter($selectedFiles, 'is_string')));
                if ($filteredSelection === []) {
                    throw ValidationException::withMessages(['publication' => __('qa-workflow.select_at_least_one_file')]);
                }
            }

            $report = is_array($run->report) ? $run->report : [];
            $report['previous_status_before_publish'] = $run->status;
            $report['operator_confirmed_at'] = now()->toIso8601String();
            $report['publish_as_draft'] = $asDraft;
            if ($filteredSelection !== null && count($filteredSelection) < count($availablePaths)) {
                $report['selected_publish_files'] = $filteredSelection;
            } else {
                unset($report['selected_publish_files']);
            }
            unset($report['publication_notice']);

            $mode = $autoMerge ? 'auto_merge' : ($asDraft ? 'draft' : 'pull_request');

            $run->update([
                'status' => 'publication_queued',
                'publication_mode' => $mode,
                'report' => $report,
                'finished_at' => null,
            ]);

            return $run;
        });

        ExecuteQaRun::dispatch($run->id);

        return $run;
    }
}
