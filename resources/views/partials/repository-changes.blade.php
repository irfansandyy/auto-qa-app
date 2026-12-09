<section class="repo-card" aria-label="{{ __('repository-workspace.changes') }}">
    @if ($repositoryRepairRuns->isNotEmpty())
        <div class="repo-card-header repo-changes-toolbar">
            <div class="repo-picker">
                <label for="repository-repair-run">{{ __('repository-workspace.repair_run') }}</label>
                <select id="repository-repair-run" x-on:change="window.location.assign($event.target.value)">
                    <option value="{{ route('projects.workspace', [$project, 'changes']) }}" @selected($repositoryFollowsLatestRun)>{{ __('qa-workflow.latest_proposal') }}</option>
                    @foreach ($repositoryRepairRuns as $repairRun)
                        <option value="{{ route('projects.workspace', [$project, 'changes', $repairRun->id]) }}" @selected(! $repositoryFollowsLatestRun && $repositoryChangeRunId === $repairRun->id)>{{ __('repository-workspace.repair_run_label', ['id' => $repairRun->number]) }} · {{ __('ui.status.'.$repairRun->status) }}</option>
                    @endforeach
                </select>
            </div>
            @if ($repositoryCandidates->count() > 1)
                <div class="repo-picker">
                    <label for="repository-candidate">{{ __('qa-workflow.candidate_version') }}</label>
                    <select id="repository-candidate" x-on:change="window.location.assign($event.target.value)">
                        <option value="{{ route('projects.workspace', [$project, 'changes', $repositoryChangeRunId]) }}" @selected(! $repositoryCandidateId)>{{ __('qa-workflow.final_candidate') }}</option>
                        @foreach ($repositoryCandidates as $candidate)
                            <option value="{{ route('projects.workspace', [$project, 'changes', $repositoryChangeRunId, 'candidate' => $candidate->id]) }}" @selected($repositoryCandidateId === $candidate->id)>{{ str($candidate->digest)->substr(0, 8) }} · {{ __('qa-workflow.verification_state.'.$candidate->verification['status']) }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($repositoryChangePullNumber)
                <a class="button button-secondary" href="{{ route('projects.workspace', [$project, 'pull-requests', 'pull' => $repositoryChangePullNumber]) }}"><x-icon name="merge" /> {{ __('repository-workspace.pr_count', ['number' => $repositoryChangePullNumber]) }}</a>
            @endif
        </div>
    @endif

    @if ($repositoryChangesTruncated)
        <p class="repo-list-note">{{ __('repository-workspace.diff_truncated') }}</p>
    @endif

    @if ($repositorySelectedRepair)
        <section class="repo-change-summary" aria-labelledby="repository-repair-heading">
            <div>
                <h2 id="repository-repair-heading">{{ __('ui.run_number', ['number' => $repositorySelectedRepair->number]) }}</h2>
                <p class="proposal-context">
                    <x-local-time :date="$repositorySelectedRepair->created_at" :identity="'proposal-'.$repositorySelectedRepair->id" />
                    <span>{{ __('ui.status.'.$repositorySelectedRepair->status) }}</span>
                </p>
                @if ($repositoryFollowsLatestRun)
                    <p class="field-hint">{{ __('qa-workflow.latest_proposal_context') }}</p>
                @endif
                @if (! $repositorySelectedCandidate && is_string($diagnosis = $repositorySelectedRepair->report['diagnosis'] ?? null))
                    <p><strong>{{ __('qa-workflow.model_diagnosis') }}</strong> {{ $diagnosis }}</p>
                @endif
                @if ($reason = $repositorySelectedRepair->verification['message'] ?? $repositorySelectedRepair->report['repair_outcome']['detail'] ?? ($repositoryChanges ? null : ($repositorySelectedRepair->report['summary'] ?? null)))
                    <p>{{ $reason }}</p>
                @endif
                @if ($repositorySelectedRepair->base_sha)
                    <code class="field-hint">{{ str($repositorySelectedRepair->base_sha)->substr(0, 12) }}</code>
                @endif
            </div>
            @if ($repositoryChanges)
                <span class="badge badge-neutral">{{ __('run-results.patch_state.'.($repositoryChangePullNumber && ! $repositorySelectedCandidate ? 'published' : (($repositorySelectedRepair->verification['passed'] ?? null) === true ? 'verified' : 'proposed'))) }}</span>
            @endif
            <a class="text-link" href="{{ route('projects.workspace', [$project, 'runs', $repositoryChangeRunId]) }}">{{ __('run-results.view_run') }}</a>
        </section>
    @endif

    @if ($repositoryChanges)
        <div class="repo-change-list">
            <p class="repo-change-count">{{ trans_choice('repository-workspace.files_changed', count($repositoryChanges)) }}</p>
            @foreach ($repositoryChanges as $changedFile)
                @if ($repositoryChangePullNumber || $repositoryChangePath === $changedFile['path'])
                    @include('partials.repository-diff', ['change' => $changedFile, 'expanded' => $repositoryChangePath === $changedFile['path'] || $loop->first, 'diffIdentity' => 'run-'.$repositoryChangeRunId])
                @else
                    <button class="repo-change-trigger" type="button" wire:key="proposal-{{ $changedFile['path'] }}" wire:click="openRepositoryChange(@js($changedFile['path']))" wire:loading.attr="disabled">
                        <x-icon name="description" />
                        <strong>{{ $changedFile['path'] }}</strong>
                        <span>{{ __('repository-workspace.open_change') }}</span>
                    </button>
                @endif
            @endforeach
        </div>
    @else
        <div class="repo-empty">
            <x-icon name="code" />
            <p>{{ __('repository-workspace.no_changes') }}</p>
        </div>
    @endif
</section>
