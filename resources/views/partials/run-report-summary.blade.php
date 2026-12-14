@php
    $report = $run->report ?? [];
    $storedSummary = is_string($report['summary'] ?? null) ? $report['summary'] : null;
    $hasGuidedResults = is_array($report['guided_scenarios'] ?? null);
    $checkedPages = is_array($report['checked_pages'] ?? null) ? count(array_unique(array_filter($report['checked_pages'], 'is_string'))) : 0;
    $sectorCoverage = is_array($report['audit']['sectors'] ?? null) ? collect($report['audit']['sectors']) : collect();
    $reviewedSectors = $sectorCoverage->whereIn('status', ['reviewed', 'partial'])->count();
    $findingsCount = $run->findings->count();
    $hasFacts = $hasGuidedResults || $checkedPages > 0 || $reviewedSectors > 0 || $findingsCount > 0;
    $publicOnlyGuidance = $run->advanced && $run->automatic && filled($run->guidance) && ! $hasGuidedResults && $checkedPages > 0;
@endphp

@if (filled($storedSummary) || $hasFacts)
    <x-run-section
        key="report-summary"
        :title="__('ui.report_summary')"
        heading-id="report-summary-heading"
        class="run-report-summary">
        <a class="text-link" href="{{ route('runs.report', $run) }}">{{ __('report.download') }}</a>
        <a class="text-link" href="{{ route('runs.report.pdf', $run) }}">{{ __('analytics.pdf') }}</a>
        @include('partials.report-analytics', ['data' => app(\App\Services\ReportAnalytics::class)->forRun($run)])
        @if ($run->isFinished())
            <livewire:report-brief :run-id="$run->id" :key="'brief-'.$run->id" />
        @endif
        @if (filled($storedSummary) && ($hasGuidedResults || ! ($hasFacts && ($report['message'] ?? null) === 'advanced_complete')))
            @php
                $renderedSummary = $hasGuidedResults
                    ? $storedSummary
                    : $activityMessage($report['message'] ?? null, $storedSummary, ['status' => $report['failure']['document_status'] ?? '']);
            @endphp
            <div class="agent-md report-summary-body">{!! \App\Support\SafeMarkdown::toDiagnosisHtml($renderedSummary) !!}</div>
        @endif
        @if ($publicOnlyGuidance)
            <p>{{ trans_choice('run-results.scope.public_only_guidance', $checkedPages) }}</p>
        @endif
        @if ($hasFacts)
            <ul class="run-report-facts" aria-label="{{ __('run-results.scope.evidence') }}">
                @if ($checkedPages > 0 && ! $publicOnlyGuidance)
                    <li>{{ trans_choice('run-results.scope.pages', $checkedPages) }}</li>
                @endif
                @if ($reviewedSectors > 0)
                    <li>{{ trans_choice('run-results.scope.sectors', $reviewedSectors) }}</li>
                @endif
                <li>{{ trans_choice('run-results.scope.findings', $findingsCount) }}</li>
            </ul>
        @endif
        @if (is_string($report['coverage'] ?? null) && ! $publicOnlyGuidance && ! $hasGuidedResults)
            <p class="field-hint">{{ $run->advanced ? (isset($report['audit']['sectors']) ? __('run-results.scope.partial') : __('ui.advanced_coverage')) : ($run->automatic ? __('ui.automatic_coverage') : $report['coverage']) }}</p>
        @endif
        @if (is_int($revisited = $report['project_memory']['revisited_pages'] ?? null) && $revisited > 0)
            <p class="field-hint">{{ trans_choice('run-results.revisited_pages', $revisited) }}</p>
        @endif
    </x-run-section>
@endif
