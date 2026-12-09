@if ($results)
    <details class="result-details rule-run-results">
        <summary>{{ __('qa-workflow.rule_results') }}</summary>
        <ul class="rule-result-list">
            @foreach ($results as $rule)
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
    </details>
@endif
