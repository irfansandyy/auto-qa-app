@php
    $progress = $run->progressSummary();
@endphp

<section class="run-progress-panel" aria-live="polite" aria-label="{{ __('ui.run_progress.heading') }}">
    <div class="run-progress-header">
        <div class="run-progress-activity-group">
            <span class="run-progress-dot" aria-hidden="true"></span>
            <p class="run-progress-activity">{{ $progress['activity'] }}</p>
        </div>
        <div class="run-progress-timing">
            <span class="run-progress-elapsed"
                x-data="traceElapsedTimer(@js($progress['started_at_iso']))"
                aria-label="{{ __('ui.run_progress.elapsed') }}"
                x-text="formatted">00:00</span>
            <span class="field-hint">{{ __('ui.run_progress.estimates.'.$progress['estimate_key']) }}</span>
        </div>
    </div>

    <div class="run-progress-track"
        role="progressbar"
        aria-label="{{ __('ui.run_progress.heading') }}"
        aria-valuenow="{{ $progress['percent'] }}"
        aria-valuemin="0"
        aria-valuemax="100">
        <div class="run-progress-fill" style="width: {{ $progress['percent'] }}%"></div>
    </div>

    <ol class="run-stepper">
        @foreach ($progress['stages'] as $stage)
            <li data-stage-state="{{ $stage['state'] }}" wire:key="run-stage-{{ $run->id }}-{{ $stage['key'] }}">
                @if ($stage['state'] === 'done')
                    <x-icon name="check" class="run-stage-icon" />
                @else
                    <span class="run-stage-marker" aria-hidden="true"></span>
                @endif
                <span>{{ $stage['label'] }}</span>
            </li>
        @endforeach
    </ol>

    @if ($progress['steps_count'] > 0 || $progress['pages_audited'] > 0 || $progress['files_audited'] > 0 || $progress['findings_count'] > 0)
        <div class="run-progress-metrics">
            @if ($progress['steps_count'] > 0)
                <span>{{ trans_choice('ui.run_progress.steps', $progress['steps_count'], ['count' => $progress['steps_count']]) }}</span>
            @endif
            @if ($progress['pages_audited'] > 0)
                <span>{{ trans_choice('ui.run_progress.pages', $progress['pages_audited'], ['count' => $progress['pages_audited']]) }}</span>
            @endif
            @if ($progress['files_audited'] > 0)
                <span>{{ trans_choice('ui.run_progress.files', $progress['files_audited'], ['count' => $progress['files_audited']]) }}</span>
            @endif
            @if ($progress['findings_count'] > 0)
                <span>{{ trans_choice('ui.run_progress.findings', $progress['findings_count'], ['count' => $progress['findings_count']]) }}</span>
            @endif
        </div>
    @endif
</section>
