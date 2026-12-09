@php
    $runPath = $repositorySelectedRepair?->publicReference();
    $fileQuery = $repositoryChangePath ? ['file' => $repositoryChangePath] : [];
    $runUrl = $runPath ? route('projects.workspace', [$project, 'runs', $runPath]) : null;
    $activeFile = collect($repositoryChanges)->firstWhere('path', $repositoryChangePath) ?? $repositoryChanges[0] ?? null;
    $verification = $repositorySelectedRepair?->verification ?? [];
    $verificationState = $verification['status'] ?? (($verification['passed'] ?? false) ? 'passed' : 'pending');
@endphp

<section class="changes-view" aria-label="{{ __('repository-workspace.changes') }}">
    @if ($repositoryRepairRuns->isNotEmpty())
        <div class="repo-changes-toolbar">
            <div class="repo-picker">
                <label for="repository-repair-run">{{ __('repository-workspace.repair_run') }}</label>
                <select id="repository-repair-run" x-on:change="window.location.assign($event.target.value)">
                    <option value="{{ route('projects.workspace', [$project, 'changes']) }}" @selected($repositoryFollowsLatestRun)>{{ __('qa-workflow.latest_proposal') }}</option>
                    @foreach ($repositoryRepairRuns as $repairRun)
                        <option value="{{ route('projects.workspace', [$project, 'changes', $repairRun->publicReference()]) }}" @selected(! $repositoryFollowsLatestRun && $repositoryChangeRunId === $repairRun->id)>{{ __('ui.run_number', ['number' => $repairRun->number]) }} · {{ __('ui.status.'.$repairRun->status) }}</option>
                    @endforeach
                </select>
            </div>
            @if ($repositorySelectedRepair && $repositoryCandidates->isNotEmpty())
                <div class="repo-picker">
                    <label for="repository-candidate">{{ __('qa-workflow.candidate_version') }}</label>
                    <select id="repository-candidate" x-on:change="window.location.assign($event.target.value)">
                        <option value="{{ route('projects.workspace', [$project, 'changes', $runPath, ...$fileQuery]) }}" @selected(! $repositoryCandidateId)>{{ __('qa-workflow.final_candidate') }}</option>
                        @foreach ($repositoryCandidates as $candidate)
                            @continue($candidate->id === ($repositorySelectedRepair->report['candidate_id'] ?? null) && $candidate->id !== $repositoryCandidateId)
                            <option value="{{ route('projects.workspace', [$project, 'changes', $runPath, 'candidate' => $candidate->id, ...$fileQuery]) }}" @selected($repositoryCandidateId === $candidate->id)>{{ str($candidate->digest)->substr(0, 8) }} · {{ __('qa-workflow.verification_state.'.($candidate->verification['status'] ?? 'pending')) }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </div>
    @endif

    @if ($repositorySelectedRepair)
        <header class="repo-change-summary">
            <div>
                <h2>{{ __('ui.run_number', ['number' => $repositorySelectedRepair->number]) }}</h2>
                <p class="proposal-context">
                    <span>{{ __('ui.status.'.$repositorySelectedRepair->status) }}</span>
                    @if ($repositoryFollowsLatestRun)
                        <span class="field-hint">{{ __('qa-workflow.latest_proposal') }}</span>
                    @endif
                    @if ($repositorySelectedRepair->base_sha)
                        <code>{{ str($repositorySelectedRepair->base_sha)->substr(0, 12) }}</code>
                    @endif
                </p>
            </div>
            <a class="text-link" href="{{ $runUrl }}">{{ __('run-results.view_run') }}</a>
        </header>
    @endif

    @if ($activeFile)
        <div class="changes-review">
            <nav class="changes-file-list" aria-label="{{ __('repository-workspace.files') }}">
                <p class="repo-change-count">{{ trans_choice('repository-workspace.files_changed', count($repositoryChanges)) }}</p>
                @foreach ($repositoryChanges as $changedFile)
                    <a class="changes-file" href="{{ route('projects.workspace', [$project, 'changes', $runPath, 'candidate' => $repositoryCandidateId, 'file' => $changedFile['path']]) }}"
                        @if ($activeFile['path'] === $changedFile['path']) aria-current="page" @endif>
                        <x-icon name="description" />
                        <span>{!! str_replace('/', '/<wbr>', e($changedFile['path'])) !!}</span>
                    </a>
                @endforeach
            </nav>
            <div class="changes-diff">
                @include('partials.repository-diff', ['change' => $activeFile, 'expanded' => true, 'diffIdentity' => 'run-'.$runPath])
                @if ($repositoryChangesTruncated)
                    <p class="repo-list-note">{{ __('repository-workspace.diff_truncated') }}</p>
                @endif
            </div>
        </div>

        <div class="changes-evidence-grid">
            @if ($repositoryRunFindings->isNotEmpty())
                <section class="changes-evidence-section" aria-labelledby="changes-observations-heading">
                    <h3 id="changes-observations-heading">{{ __('repository-workspace.browser_observations') }}</h3>
                    <ul class="changes-observations-list">
                        @foreach ($repositoryRunFindings as $finding)
                            <li>
                                <a class="inline-link" href="{{ $runUrl }}#finding-{{ $finding->id }}">{{ $finding->title }}</a>
                                <span class="badge {{ in_array($finding->severity, ['critical', 'high'], true) ? 'badge-warning' : 'badge-neutral' }}">{{ __('ui.severity.'.$finding->severity) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if (! $repositorySelectedCandidate && is_string($diagnosis = $repositorySelectedRepair->report['diagnosis'] ?? null))
                <section class="changes-evidence-section" aria-labelledby="changes-diagnosis-heading">
                    <h3 id="changes-diagnosis-heading">{{ __('qa-workflow.model_diagnosis') }}</h3>
                    <p>{{ $diagnosis }}</p>
                </section>
            @endif

            <section class="changes-evidence-section" aria-labelledby="changes-verification-heading">
                <h3 id="changes-verification-heading">{{ __('ui.verification_results') }}</h3>
                <p class="changes-state-line">
                    <span class="badge {{ $verificationState === 'passed' ? 'badge-success' : ($verificationState === 'failed' ? 'badge-warning' : 'badge-neutral') }}">{{ __('qa-workflow.verification_state.'.$verificationState) }}</span>
                    @if (is_string($verification['message'] ?? null))
                        <span>{{ $verification['message'] }}</span>
                    @endif
                </p>
                @if (array_intersect(array_keys($verification), array_keys(__('run-results.gates'))) !== [])
                    <dl class="changes-gate-list">
                        @foreach (__('run-results.gates') as $gate => $label)
                            @if (array_key_exists($gate, $verification))
                                <div>
                                    <dt>{{ $label }}</dt>
                                    <dd>{{ __('run-results.gate_status.'.(($verification[$gate] ?? null) === true ? 'passed' : 'failed')) }}</dd>
                                </div>
                            @endif
                        @endforeach
                    </dl>
                @endif
            </section>

            @if ($repositoryChangePullNumber && ! $repositorySelectedCandidate)
                <section class="changes-evidence-section" aria-labelledby="changes-publication-heading">
                    <h3 id="changes-publication-heading">{{ __('qa-workflow.publication') }}</h3>
                    <p><a class="text-link" href="{{ route('projects.workspace', [$project, 'pull-requests', 'pull' => $repositoryChangePullNumber]) }}">{{ __('repository-workspace.pr_count', ['number' => $repositoryChangePullNumber]) }}</a></p>
                </section>
            @elseif ($canPublishChangeRun)
                <section class="changes-evidence-section" aria-labelledby="changes-publication-heading">
                    <h3 id="changes-publication-heading">{{ __('qa-workflow.publication') }}</h3>
                    @error('publication') <p class="notice notice-error" role="alert">{{ $message }}</p> @enderror
                    <div class="action-row repair-publish-actions">
                        <button type="button" class="button button-primary" wire:click="publishReviewedRepair(false)" wire:confirm="{{ __('run-results.confirm_draft') }}" wire:loading.attr="disabled" wire:target="publishReviewedRepair">
                            {{ __('run-results.create_draft') }}
                        </button>
                        <button type="button" class="button button-secondary" wire:click="publishReviewedRepair(true)" wire:confirm="{{ __('run-results.confirm_auto_merge') }}" wire:loading.attr="disabled" wire:target="publishReviewedRepair">
                            {{ __('run-results.create_auto_merge') }}
                        </button>
                    </div>
                </section>
            @endif
        </div>
    @elseif (! $repositoryError)
        <div class="changes-empty-state">
            <p class="changes-empty">{{ $repositorySelectedRepair?->report['repair_outcome']['detail'] ?? ($repositorySelectedRepair ? __('repository-workspace.no_changes_for_run') : __('repository-workspace.no_changes')) }}</p>
            <div class="action-row">
                @if ($runUrl)
                    <a class="button button-secondary" href="{{ $runUrl }}">{{ __('run-results.view_run') }}</a>
                    @if ($repositoryRunFindings->isNotEmpty())
                        <a class="text-link" href="{{ $runUrl }}#findings">{{ __('repository-workspace.view_findings') }}</a>
                    @endif
                @else
                    <a class="button button-secondary" href="{{ route('projects.workspace', [$project, 'runs']) }}">{{ __('repository-workspace.back_to_runs') }}</a>
                @endif
            </div>
        </div>
    @endif
</section>
