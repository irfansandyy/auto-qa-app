@php
    $scenarioLabels = __('run-results.scenarios.status');
    $scenarios = collect($run->report['guided_scenarios'] ?? [])->filter(fn ($scenario) => is_array($scenario)
        && is_string($scenario['status'] ?? null) && isset($scenarioLabels[$scenario['status']])
        && is_string($scenario['title'] ?? null) && filled($scenario['title']));
    $guidedBudget = $run->report['guided_budget'] ?? [];
    $usedSteps = $guidedBudget['steps'] ?? null;
    $stepLimit = $guidedBudget['limit'] ?? null;
    $rulesConsidered = $guidedBudget['rules_considered'] ?? null;
    $sourceFiles = array_slice(array_filter($guidedBudget['source_files_read'] ?? [], 'is_string'), 0, 5);
@endphp

@if (is_array($run->report['guided_scenarios'] ?? null) || filled($guidedBudget))
    <section class="finding-section" aria-labelledby="guided-scenarios-heading">
        <h3 id="guided-scenarios-heading">{{ __('run-results.scenarios.heading') }}</h3>
        @if ($scenarios->isEmpty())
            <p>{{ __('run-results.scenarios.empty') }}</p>
        @else
            <ul class="guided-scenario-list">
                @foreach ($scenarios as $scenario)
                    <li class="finding">
                        <div class="finding-heading">
                            <h4>{{ $scenario['title'] }}</h4>
                            <span class="badge {{ match ($scenario['status']) {'passed' => 'badge-success', 'failed' => 'badge-warning', default => 'badge-neutral'} }}">
                                {{ $scenarioLabels[$scenario['status']] }}
                            </span>
                        </div>
                        @if (is_array($scenario['reproduction_steps'] ?? null) && filled($scenario['suggested_code_fix'] ?? null))
                            <dl>
                                <dt>{{ __('run-results.scenarios.reproduction') }}</dt>
                                <dd>
                                    <ol>
                                        @foreach ($scenario['reproduction_steps'] as $step)
                                            <li>{{ $step }}</li>
                                        @endforeach
                                    </ol>
                                </dd>
                                <dt>{{ __('run-results.scenarios.root_cause') }}</dt>
                                <dd>{{ $scenario['root_cause_analysis'] }}</dd>
                                <dt>{{ __('run-results.scenarios.proposed_fix') }}</dt>
                                <dd>{{ $scenario['suggested_code_fix'] }}</dd>
                            </dl>
                            @if (filled($scenario['preview_artifact'] ?? null))
                                <a class="text-link" href="{{ route('runs.evidence', [$run, $scenario['preview_artifact']]) }}" target="_blank" rel="noopener noreferrer">{{ __('ui.view_screenshot') }}</a>
                            @endif
                        @elseif (filled($scenario['expected'] ?? null) || filled($scenario['observed'] ?? null))
                            <dl>
                                @if (is_string($scenario['expected'] ?? null) && filled($scenario['expected']))
                                    <dt>{{ __('ui.expected') }}</dt>
                                    <dd>{{ $scenario['expected'] }}</dd>
                                @endif
                                @if (is_string($scenario['observed'] ?? null) && filled($scenario['observed']))
                                    <dt>{{ __('ui.observed') }}</dt>
                                    <dd>{{ $scenario['observed'] }}</dd>
                                @endif
                            </dl>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if (is_int($usedSteps) && is_int($stepLimit) && $stepLimit > 0)
            <p class="field-hint">{{ __('run-results.scenarios.steps', ['used' => $usedSteps, 'limit' => $stepLimit]) }}</p>
        @endif
        @if (is_int($rulesConsidered) && $rulesConsidered > 0)
            <p class="field-hint">{{ trans_choice('run-results.scenarios.rules_considered', $rulesConsidered) }}</p>
        @endif
        @if ($sourceFiles !== [])
            <p class="field-hint">{{ __('run-results.scenarios.source_files', ['files' => implode(', ', $sourceFiles)]) }}</p>
        @endif
        @if (($guidedBudget['direct_checks_used'] ?? false) === true)
            <p class="field-hint">{{ __('run-results.scenarios.direct_checks') }}</p>
        @endif
        @if (($guidedBudget['exhausted'] ?? false) === true)
            <p>{{ __('run-results.scenarios.budget_reached') }}</p>
        @endif
    </section>
@endif
