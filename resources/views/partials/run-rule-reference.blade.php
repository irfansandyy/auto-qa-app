@if (is_array($runRuleGuide = $run->report['rule_guide'] ?? null) && $runRuleGuide !== [])
    <x-run-section
        key="rule-reference"
        :title="__('dashboard-panels.runs.rule_reference')"
        heading-id="run-rule-reference-heading"
        class="run-rule-reference"
        :default-collapsed="true">
        <p class="field-hint">{{ __('dashboard-panels.runs.rule_reference_help') }}</p>
        <ul>
            @foreach ($runRuleGuide as $rule)
                @if (is_array($rule) && is_string($rule['id'] ?? null) && is_string($rule['title'] ?? null))
                    <li><code>{{ $rule['id'] }}</code> <span lang="en">{{ $rule['title'] }}</span></li>
                @endif
            @endforeach
        </ul>
    </x-run-section>
@endif
