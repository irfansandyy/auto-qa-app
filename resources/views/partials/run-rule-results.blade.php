@php
    $executableResults = array_values(array_filter($results ?? [], fn (array $rule): bool => ($rule['status'] ?? null) !== 'guidance_only'));
    $passedCount = count(array_filter($executableResults, fn (array $rule): bool => ($rule['status'] ?? null) === 'passed'));
    $failedCount = count(array_filter($executableResults, fn (array $rule): bool => ($rule['status'] ?? null) === 'failed'));
    $skippedCount = count(array_filter($executableResults, fn (array $rule): bool => in_array($rule['status'] ?? null, ['skipped', 'unavailable'], true)));
@endphp

@if ($executableResults !== [])
    <x-run-section
        key="rule-results"
        :title="__('qa-workflow.rule_results')"
        heading-id="rule-results-heading"
        class="rule-run-results"
        :default-collapsed="true">
        <x-slot:meta>
            <span class="rule-summary-counts">{{ __('qa-workflow.rule_summary_counts', ['passed' => $passedCount, 'failed' => $failedCount, 'skipped' => $skippedCount]) }}</span>
        </x-slot:meta>
        <ul class="rule-result-list">
            @foreach ($executableResults as $rule)
                <li wire:key="rule-result-{{ $run->id }}-{{ $rule['id'] }}">
                    <div class="rule-result-heading">
                        <div>
                            <a class="inline-link" href="{{ route('projects.workspace', [$project, 'rules', 'q' => $rule['id']]) }}"><code>{{ $rule['id'] }}</code></a>
                            <span class="field-hint">v{{ $rule['version'] }}</span>
                            <p lang="en">{{ $rule['title'] }}</p>
                        </div>
                        <span class="badge {{ $rule['status'] === 'passed' ? 'badge-success' : ($rule['status'] === 'failed' ? 'badge-warning' : 'badge-neutral') }}">
                            {{ __('qa-workflow.rule_status.'.$rule['status']) }}
                        </span>
                    </div>
                    @if (filled($rule['reason'] ?? null) && in_array($rule['status'], ['skipped', 'unavailable'], true))
                        <p class="field-hint">{{ __('qa-workflow.skip_reasons.'.$rule['reason']) }}</p>
                    @endif
                    @foreach ($rule['evidence'] ?? [] as $sample)
                        <p class="field-hint">
                            @isset($sample['page']) <code>{{ $sample['page'] }}</code> @endisset
                            @isset($sample['files']) {{ __('qa-workflow.files_sampled', ['count' => $sample['files']]) }} @endisset
                            @isset($sample['http_status']) · HTTP {{ $sample['http_status'] }} @endisset
                            @isset($sample['overflow_px']) · {{ __('qa-workflow.overflow_measure', ['value' => $sample['overflow_px']]) }} @endisset
                            @isset($sample['unlabeled_controls']) · {{ __('qa-workflow.label_measure', ['value' => $sample['unlabeled_controls']]) }} @endisset
                            @isset($sample['visible_content']) · {{ __($sample['visible_content'] ? 'qa-workflow.content_visible' : 'qa-workflow.content_missing') }} @endisset
                        </p>
                    @endforeach
                    @foreach ($rule['finding_ids'] ?? [] as $findingId)
                        <a class="inline-link" href="#finding-{{ $findingId }}">{{ __('qa-workflow.finding_number', ['number' => $findingId]) }}</a>
                    @endforeach
                </li>
            @endforeach
        </ul>
    </x-run-section>
@endif
