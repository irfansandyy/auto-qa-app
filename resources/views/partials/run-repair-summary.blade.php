@php
    $diagnosis = $run->report['diagnosis'] ?? null;
    $publicationNotice = $run->report['publication_notice'] ?? null;
    $repairPaths = is_array($run->patch_files) ? array_filter(array_keys($run->patch_files), 'is_string') : [];
    $verification = is_array($run->verification) ? $run->verification : [];
    $repairOutcome = $run->report['repair_outcome']['detail'] ?? null;
    if (blank($repairOutcome) && $run->run_mode === 'check_and_fix' && $runFinished && ! $repairPaths && ! $runPullNumber && $run->status !== 'cancelled') {
        $repairOutcome = match (true) {
            ($run->report['source_reference']['origin'] ?? null) === 'github_latest' => __('run-results.repair_outcome.unverified_revision'),
            default => __('run-results.repair_outcome.no_changes'),
        };
    }
@endphp

@if (filled($repairPaths) || is_string($diagnosis) || is_string($publicationNotice) || filled($verification) || is_string($repairOutcome))
    <x-run-section
        key="repair-summary"
        :title="__('run-results.repair')"
        heading-id="repair-summary-heading"
        class="repair-summary">
        @if (is_string($repairOutcome))
            <p class="repair-outcome-lead">{{ $repairOutcome }}</p>
        @endif
        @if (is_string($diagnosis) && trim($diagnosis) !== '')
            <div class="repair-diagnosis">
                <p class="repair-diagnosis-label">{{ __('qa-workflow.model_diagnosis') }}</p>
                <div class="agent-md repair-diagnosis-body">{!! \App\Support\SafeMarkdown::toDiagnosisHtml($diagnosis) !!}</div>
            </div>
        @endif

        @if (isset($run->report['attempted_findings']))
            <dl class="repair-evidence-links">
                @foreach (['attempted_findings', 'proposal_targets', 'verified_findings', 'remaining_findings'] as $group)
                    <div>
                        <dt>{{ __('qa-workflow.'.$group) }}</dt>
                        <dd>
                            @forelse ($run->report[$group] ?? [] as $findingId)
                                <a class="inline-link" href="#finding-{{ $findingId }}">#{{ $findingId }}</a>
                            @empty
                                <span class="field-hint">{{ __('qa-workflow.no_linked_findings') }}</span>
                            @endforelse
                        </dd>
                    </div>
                @endforeach
            </dl>
        @endif

        @if ($repairPaths)
            <p class="repair-file-caption">
                {{ trans_choice('run-results.changed_files', count($repairPaths)) }}
                <span class="badge badge-neutral">{{ __('run-results.patch_state.'.($runPullNumber ? 'published' : (($verification['passed'] ?? null) === true ? 'verified' : 'proposed'))) }}</span>
            </p>
            <ul class="repair-file-list">
                @foreach ($repairPaths as $path)
                    <li><code>{{ $path }}</code></li>
                @endforeach
            </ul>
            <a class="button button-secondary run-changes-link" href="{{ route('projects.workspace', [$project, 'changes', $run->publicReference()]) }}">
                <x-icon name="code" /> {{ __('run-results.review_changes') }}
            </a>
        @elseif ($runFinished && $run->run_mode === 'check_and_fix')
            <a class="text-link" href="{{ route('projects.workspace', [$project, 'changes', $run->publicReference()]) }}">{{ __('repository-workspace.changes') }}</a>
        @endif

        @if (is_string($publicationNotice))
            <p class="field-hint">{{ $publicationNotice }}</p>
        @endif

        @if ($canPublishRun)
            @error('publication') <p class="notice notice-error" role="alert">{{ $message }}</p> @enderror
            <div class="action-row repair-publish-actions">
                <button type="button" class="button button-secondary" wire:click="reviewedRepair({{ $run->id }}, false)" wire:confirm="{{ __('run-results.confirm_draft') }}" wire:loading.attr="disabled" wire:target="reviewedRepair">
                    {{ __('run-results.create_draft') }}
                </button>
                <button type="button" class="button button-secondary" wire:click="reviewedRepair({{ $run->id }}, true)" wire:confirm="{{ __('run-results.confirm_auto_merge') }}" wire:loading.attr="disabled" wire:target="reviewedRepair">
                    {{ __('run-results.create_auto_merge') }}
                </button>
            </div>
        @endif
    </x-run-section>
@endif

@if ($verification)
    <details class="result-details">
        <summary>
            <span>{{ __('ui.verification_results') }}</span>
            <x-icon name="expand-more" class="dropdown-indicator" />
        </summary>
        <p class="field-hint">{{ __('run-results.verification.'.(($verification['passed'] ?? null) === true ? 'passed' : 'incomplete')) }}</p>
        <dl class="repair-verification-list">
            @foreach (__('run-results.gates') as $gate => $label)
                @php
                    $check = $verification['checks'][$gate] ?? null;
                    $gateStatus = ($verification[$gate] ?? null) === true ? 'passed' : (is_array($check) ? 'failed' : 'not_recorded');
                @endphp
                <div>
                    <dt>{{ $label }}</dt>
                    <dd>
                        <span class="badge {{ $gateStatus === 'passed' ? 'badge-success' : ($gateStatus === 'failed' ? 'badge-warning' : 'badge-neutral') }}">{{ __('run-results.gate_status.'.$gateStatus) }}</span>
                        @if (is_int($check['tests'] ?? null))
                            <span class="field-hint">{{ trans_choice('run-results.tests', $check['tests']) }}</span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </details>
@endif

@if ($runPullNumber)
    @php
        $publicationState = $run->report['publication_state'] ?? 'draft';
        $pullIsOpen = in_array($publicationState, ['opened', 'auto_merge_enabled'], true);
    @endphp
    <div class="pr-result">
        <div>
            <strong>{{ __($pullIsOpen ? 'run-results.publication.'.$publicationState : 'ui.draft_pr_ready') }}</strong>
            <p>{{ __($publicationState === 'auto_merge_enabled' ? 'run-results.publication.auto_merge_hint' : 'ui.review_repair_hint') }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('dashboard', ['project' => $project->id, 'panel' => 'pull-requests', 'pull' => $runPullNumber]) }}">
            <x-icon name="github" /> {{ __($pullIsOpen ? 'run-results.review_pr' : 'ui.review_draft_pr') }}
        </a>
    </div>
@endif
