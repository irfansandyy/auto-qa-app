@php
    $diagnosis = $run->report['diagnosis'] ?? null;
    $publicationNotice = $run->report['publication_notice'] ?? null;
    $repairPaths = is_array($run->patch_files) ? array_filter(array_keys($run->patch_files), 'is_string') : [];
    $verification = is_array($run->verification) ? $run->verification : [];
    $sandboxSummary = \App\Support\VerificationSummary::fromVerification($verification, is_array($run->patch_files) ? $run->patch_files : null);
    $finalSandboxChecks = $sandboxSummary['final'];
    $earlierSandboxChecks = $sandboxSummary['earlier'];
    $sandboxVerified = ($verification['sandbox_verified'] ?? false) === true
        || ($verification['status'] ?? null) === 'sandbox_passed';
    $verificationPassed = ($verification['passed'] ?? null) === true || $sandboxVerified;
    $verificationState = is_string($verification['status'] ?? null) && $verification['status'] !== ''
        ? $verification['status']
        : ($verificationPassed ? 'passed' : 'pending');
    $gateLabels = __('run-results.gates');
    $hasLegacyGates = array_intersect(array_keys($verification), array_keys($gateLabels)) !== []
        || (is_array($verification['checks'] ?? null) && array_intersect(array_keys($verification['checks']), array_keys($gateLabels)) !== []);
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
                <span class="badge badge-neutral">{{ __('run-results.patch_state.'.($runPullNumber ? 'published' : ($verificationPassed ? 'verified' : 'proposed'))) }}</span>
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
    <x-run-section
        key="verification-results"
        :title="__('ui.verification_results')"
        heading-id="verification-results-heading"
        class="repair-verification-section">
        <x-slot:meta>
            <span class="badge {{ in_array($verificationState, ['passed', 'sandbox_passed'], true) ? 'badge-success' : ($verificationState === 'failed' ? 'badge-warning' : 'badge-neutral') }}">
                {{ __('qa-workflow.verification_state.'.$verificationState) }}
            </span>
        </x-slot:meta>
        <p class="field-hint">
            {{ is_string($verification['message'] ?? null) && trim($verification['message']) !== ''
                ? $verification['message']
                : __('run-results.verification.'.($verificationPassed ? 'passed' : 'incomplete')) }}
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
                            <span class="badge {{ $check['ok'] ? 'badge-success' : 'badge-warning' }}">
                                {{ $check['ok'] ? __('qa-workflow.rule_status.passed') : __('qa-workflow.rule_status.failed') }}
                            </span>
                        </dd>
                    </div>
                @endforeach
            </dl>

            @if ($earlierSandboxChecks !== [])
                <details class="verification-earlier-details">
                    <summary>
                        <span>{{ trans_choice('run-results.sandbox.earlier_attempts', count($earlierSandboxChecks), ['count' => count($earlierSandboxChecks)]) }}</span>
                        <x-icon name="expand-more" class="dropdown-indicator" />
                    </summary>
                    <dl class="repair-verification-ledger repair-verification-ledger-muted">
                        @foreach ($earlierSandboxChecks as $check)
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
                                    <span class="badge {{ $check['ok'] ? 'badge-success' : 'badge-warning' }}">
                                        {{ $check['ok'] ? __('qa-workflow.rule_status.passed') : __('qa-workflow.rule_status.failed') }}
                                    </span>
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </details>
            @endif
        @endif

        @if ($hasLegacyGates || $finalSandboxChecks === [])
            <dl class="repair-verification-ledger">
                @foreach ($gateLabels as $gate => $label)
                    @php
                        $check = $verification['checks'][$gate] ?? null;
                        $gateStatus = ($verification[$gate] ?? null) === true ? 'passed' : (is_array($check) ? 'failed' : 'not_recorded');
                    @endphp
                    <div>
                        <dt>
                            <span class="verification-gate-title">{{ $label }}</span>
                            @if (is_int($check['tests'] ?? null))
                                <span class="field-hint">{{ trans_choice('run-results.tests', $check['tests']) }}</span>
                            @endif
                        </dt>
                        <dd>
                            <span class="badge {{ $gateStatus === 'passed' ? 'badge-success' : ($gateStatus === 'failed' ? 'badge-warning' : 'badge-neutral') }}">{{ __('run-results.gate_status.'.$gateStatus) }}</span>
                        </dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </x-run-section>
@endif
