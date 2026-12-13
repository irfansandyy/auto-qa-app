@php
    $runPath = $repositorySelectedRepair?->publicReference();
    $fileQuery = $repositoryChangePath ? ['file' => $repositoryChangePath] : [];
    $runUrl = $runPath ? route('projects.workspace', [$project, 'runs', $runPath]) : null;
    $activeFile = collect($repositoryChanges)->firstWhere('path', $repositoryChangePath) ?? $repositoryChanges[0] ?? null;
    $verification = $repositorySelectedRepair?->verification ?? [];
    $verificationState = $verification['status'] ?? (($verification['passed'] ?? false) ? 'passed' : 'pending');
    $sandboxSummary = \App\Support\VerificationSummary::fromVerification(
        is_array($verification) ? $verification : [],
        is_array($repositorySelectedRepair?->patch_files ?? null) ? $repositorySelectedRepair->patch_files : null,
    );
    $finalSandboxChecks = $sandboxSummary['final'];
    $publicationState = $repositorySelectedRepair?->report['publication_state'] ?? null;
    $publicationNotice = $repositorySelectedRepair?->report['publication_notice'] ?? null;
    $addressedIds = is_array($repositorySelectedRepair?->report['proposal_targets'] ?? null) ? $repositorySelectedRepair->report['proposal_targets'] : [];
    $availability = is_array($publishAvailability ?? null) ? $publishAvailability : null;
    $allFileCount = count($repositoryChanges);
    $selectedCount = count($selectedChangeFiles);
    $showSelection = $canPublishChangeRun && $allFileCount > 0 && ! $repositoryChangePullNumber;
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
                    @if ($addressedIds !== [])
                        <span class="field-hint">{{ trans_choice('repository-workspace.findings_addressed_count', count($addressedIds), ['count' => count($addressedIds)]) }}</span>
                    @endif
                </p>
            </div>
            <a class="text-link" href="{{ $runUrl }}">{{ __('run-results.view_run') }}</a>
        </header>
    @endif

    @if ($activeFile)
        @if ($repositoryChangePullNumber && ! $repositorySelectedCandidate)
            <section class="changes-accept-bar" aria-labelledby="changes-publication-top-heading">
                <div class="changes-accept-meta">
                    <h3 id="changes-publication-top-heading">{{ __('qa-workflow.publication') }}</h3>
                    <p class="field-hint">
                        @if ($publicationState === 'merged')
                            {{ __('qa-workflow.pr_merged') }}
                        @elseif ($publicationState === 'auto_merge_enabled')
                            {{ __('qa-workflow.auto_merge_enabled') }}
                        @else
                            {{ __('qa-workflow.pr_opened') }}
                        @endif
                    </p>
                </div>
                <div class="action-row">
                    <a class="button button-primary" href="{{ route('projects.workspace', [$project, 'pull-requests', 'pull' => $repositoryChangePullNumber]) }}">
                        <x-icon name="github" />
                        {{ __('repository-workspace.pr_count', ['number' => $repositoryChangePullNumber]) }}
                    </a>
                </div>
            </section>
        @elseif ($canPublishChangeRun)
            <section class="changes-accept-bar" aria-labelledby="changes-accept-heading">
                <div class="changes-accept-meta">
                    <div class="changes-accept-title-row">
                        <h3 id="changes-accept-heading">{{ __('repository-workspace.review_and_accept') }}</h3>
                        <span class="badge {{ ($availability['verified'] ?? false) ? 'badge-success' : 'badge-neutral' }}">
                            {{ ($availability['verified'] ?? false) ? __('repository-workspace.ready_to_pull') : __('repository-workspace.confirm_before_pull') }}
                        </span>
                    </div>
                    <p class="field-hint">
                        {{ __('repository-workspace.selected_files_count', ['selected' => $selectedCount, 'total' => $allFileCount]) }}
                        @if ($availability['needs_confirmation'] ?? false)
                            · {{ __('repository-workspace.review_diff_before_confirm') }}
                        @endif
                    </p>
                    @error('publication') <p class="notice notice-error" role="alert">{{ $message }}</p> @enderror
                    @if (is_string($publicationNotice) && $publicationNotice !== '')
                        <p class="notice notice-warning" role="status">{{ $publicationNotice }}</p>
                    @endif
                </div>
                <div class="action-row repair-publish-actions">
                    <button type="button" class="button button-primary"
                        wire:click="publishReviewedRepair(false, false)"
                        wire:confirm="{{ __('run-results.confirm_pr') }}"
                        wire:loading.attr="disabled"
                        wire:target="publishReviewedRepair"
                        @disabled($selectedCount === 0)>
                        <x-icon name="github" />
                        {{ __('run-results.accept_create_pr') }}
                    </button>
                    <button type="button" class="button button-secondary"
                        wire:click="publishReviewedRepair(true, false)"
                        wire:confirm="{{ __('run-results.confirm_auto_merge') }}"
                        wire:loading.attr="disabled"
                        wire:target="publishReviewedRepair"
                        @disabled($selectedCount === 0)>
                        {{ __('run-results.accept_pull_to_repo') }}
                    </button>
                    <button type="button" class="button button-quiet"
                        wire:click="publishReviewedRepair(false, true)"
                        wire:confirm="{{ __('run-results.confirm_draft') }}"
                        wire:loading.attr="disabled"
                        wire:target="publishReviewedRepair"
                        @disabled($selectedCount === 0)>
                        {{ __('run-results.create_draft') }}
                    </button>
                </div>
            </section>
        @elseif ($availability && ! ($availability['has_pr'] ?? false) && ! $repositorySelectedCandidate && is_string($availability['reason'] ?? null) && $availability['reason'] !== 'no_patch')
            <section class="changes-accept-bar changes-accept-blocked" aria-labelledby="changes-publication-blocked-heading">
                <div class="changes-accept-meta">
                    <h3 id="changes-publication-blocked-heading">{{ __('repository-workspace.review_and_accept') }}</h3>
                    <p class="field-hint">
                        @if ($availability['needs_write_access'] ?? false)
                            {{ __('repository-workspace.publish_needs_write_access') }}
                        @elseif ($availability['has_active_run'] ?? false)
                            {{ __('repository-workspace.publish_wait_active_run') }}
                        @elseif (($availability['reason'] ?? null) === 'commit_mismatch')
                            {{ __('repository-workspace.publish_commit_mismatch') }}
                        @else
                            {{ __('qa-workflow.review_publish_unavailable') }}
                        @endif
                    </p>
                </div>
                @if ($availability['needs_write_access'] ?? false)
                    <a class="button button-secondary" href="{{ route('dashboard', ['panel' => 'settings']) }}#github-connection">
                        {{ __('dashboard-panels.github.account_settings') }}
                    </a>
                @endif
            </section>
        @endif

        <div class="changes-review">
            <nav class="changes-file-list" aria-label="{{ __('repository-workspace.files') }}">
                <div class="changes-file-list-header">
                    <p class="repo-change-count">{{ trans_choice('repository-workspace.files_changed', $allFileCount) }}</p>
                    @if ($showSelection)
                        <button type="button" class="text-link changes-select-toggle" wire:click="toggleSelectAllChangeFiles">
                            {{ $selectedCount === $allFileCount ? __('repository-workspace.deselect_all') : __('repository-workspace.select_all') }}
                        </button>
                    @endif
                </div>
                @foreach ($repositoryChanges as $changedFile)
                    <div class="changes-file-row">
                        @if ($showSelection)
                            <label class="changes-file-check" title="{{ __('repository-workspace.include_in_pr') }}">
                                <input type="checkbox" wire:model.live="selectedChangeFiles" value="{{ $changedFile['path'] }}">
                                <span class="sr-only">{{ $changedFile['path'] }}</span>
                            </label>
                        @endif
                        <a class="changes-file" href="{{ route('projects.workspace', [$project, 'changes', $runPath, 'candidate' => $repositoryCandidateId, 'file' => $changedFile['path']]) }}"
                            @if ($activeFile['path'] === $changedFile['path']) aria-current="page" @endif>
                            <x-icon name="description" />
                            <span>{!! str_replace('/', '/<wbr>', e($changedFile['path'])) !!}</span>
                        </a>
                    </div>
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
                                @if (in_array($finding->id, $addressedIds, true))
                                    <span class="badge badge-success">{{ __('repository-workspace.addressed') }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if (! $repositorySelectedCandidate && is_string($diagnosis = $repositorySelectedRepair->report['diagnosis'] ?? null) && trim($diagnosis) !== '')
                <section class="changes-evidence-section" aria-labelledby="changes-diagnosis-heading">
                    <h3 id="changes-diagnosis-heading">{{ __('qa-workflow.model_diagnosis') }}</h3>
                    <div class="agent-md changes-diagnosis-body">{!! \App\Support\SafeMarkdown::toDiagnosisHtml($diagnosis) !!}</div>
                </section>
            @endif

            <section class="changes-evidence-section" aria-labelledby="changes-verification-heading">
                <h3 id="changes-verification-heading">{{ __('ui.verification_results') }}</h3>
                <p class="changes-state-line">
                    <span class="badge {{ in_array($verificationState, ['passed', 'sandbox_passed'], true) ? 'badge-success' : ($verificationState === 'failed' ? 'badge-warning' : 'badge-neutral') }}">{{ __('qa-workflow.verification_state.'.$verificationState) }}</span>
                    @if (is_string($verification['message'] ?? null))
                        <span>{{ $verification['message'] }}</span>
                    @endif
                </p>
                @if ($finalSandboxChecks !== [])
                    <dl class="repair-verification-ledger">
                        @foreach ($finalSandboxChecks as $check)
                            <div>
                                <dt>
                                    <code class="verification-gate-title-code">{{ $check['command'] }}</code>
                                    @if ($check['detail'] !== null)
                                        <span class="field-hint">{{ $check['detail'] }}</span>
                                    @endif
                                </dt>
                                <dd>
                                    @if ($check['duration'] !== null)
                                        <span class="verification-gate-duration">{{ $check['duration'] }}</span>
                                    @endif
                                    <span class="badge {{ $check['ok'] ? 'badge-success' : 'badge-warning' }}">{{ $check['ok'] ? __('qa-workflow.rule_status.passed') : __('qa-workflow.rule_status.failed') }}</span>
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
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
