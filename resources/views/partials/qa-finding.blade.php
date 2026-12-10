@php
    $evidence = is_array($finding->evidence) ? $finding->evidence : [];
    $findingSector = $evidence['sector'] ?? null;
    $findingCategory = $evidence['category'] ?? null;
    $findingSectorLabel = is_string($findingSector) ? __('qa-sectors.names')[$findingSector] ?? null : null;
    $findingCategoryLabel = $findingSectorLabel ?? (is_string($findingCategory) ? __('ui.audit.category')[$findingCategory] ?? null : null);
    $findingRule = $evidence['rule'] ?? $evidence['code'] ?? null;
    $advisoryUrl = $evidence['advisory_url'] ?? null;
    $sourceUrl = is_string($evidence['source_url'] ?? null) && \App\Services\FindingEvidenceEnricher::isAllowedReferenceUrl($evidence['source_url'])
        ? $evidence['source_url']
        : null;
    $screenshotArtifact = $evidence['artifact'] ?? $evidence['preview_artifact'] ?? null;
    $hasScreenshot = is_string($screenshotArtifact) && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $screenshotArtifact) === 1;
    $codeSnippet = is_array($evidence['code_snippet'] ?? null) && is_string($evidence['code_snippet']['code'] ?? null)
        ? $evidence['code_snippet']
        : null;
    $domSamples = is_array($evidence['dom_samples'] ?? null) ? array_slice(array_filter($evidence['dom_samples'], 'is_array'), 0, 5) : [];
    $observedHeaders = is_array($evidence['observed_headers'] ?? null) ? $evidence['observed_headers'] : [];
    $reproSteps = is_array($evidence['reproduction_steps'] ?? null)
        ? array_values(array_filter($evidence['reproduction_steps'], static fn (mixed $s): bool => is_string($s) && trim($s) !== ''))
        : [];
    $rootCause = is_string($evidence['root_cause_analysis'] ?? null) && trim($evidence['root_cause_analysis']) !== ''
        && trim($evidence['root_cause_analysis']) !== trim((string) $finding->actual)
        ? trim($evidence['root_cause_analysis'])
        : null;
    $references = [];
    $seenRefUrls = [];
    foreach ((array) ($evidence['references'] ?? []) as $ref) {
        if (is_array($ref) && is_string($ref['label'] ?? null) && is_string($ref['url'] ?? null)
            && \App\Services\FindingEvidenceEnricher::isAllowedReferenceUrl($ref['url'])
            && ! isset($seenRefUrls[$ref['url']])) {
            $seenRefUrls[$ref['url']] = true;
            $references[] = ['label' => $ref['label'], 'url' => $ref['url']];
        }
    }
    if (is_string($advisoryUrl) && ! isset($seenRefUrls[$advisoryUrl])
        && \App\Services\FindingEvidenceEnricher::isAllowedReferenceUrl($advisoryUrl)) {
        $seenRefUrls[$advisoryUrl] = true;
        $references[] = ['label' => __('ui.audit.advisory'), 'url' => $advisoryUrl];
    }
    if ($references === []) {
        foreach (app(\App\Services\FindingEvidenceEnricher::class)->referencesFor($evidence) as $fallbackRef) {
            if (! isset($seenRefUrls[$fallbackRef['url']])) {
                $seenRefUrls[$fallbackRef['url']] = true;
                $references[] = $fallbackRef;
            }
        }
    }

    $findingFacts = [];
    if (is_string($package = $evidence['package'] ?? null) && is_string($version = $evidence['version'] ?? ($evidence['installed_version'] ?? null))) {
        $findingFacts['installed'] = "$package $version";
    }
    foreach (['fixed_versions', 'cves', 'kev_cves'] as $field) {
        $values = $evidence[$field] ?? null;
        if (is_array($values) && ($values = array_filter($values, 'is_string'))) {
            $findingFacts[$field] = implode(', ', array_slice($values, 0, 8));
        }
    }
    if (in_array($viewport = $evidence['viewport'] ?? null, ['desktop', 'mobile'], true)) {
        $findingFacts['viewport'] = __('run-results.finding.viewport_label.'.$viewport);
    }
@endphp
<article id="finding-{{ $finding->id }}" class="finding" wire:key="finding-{{ $finding->id }}">
    <div class="finding-heading">
        <div>
            @if ($findingCategoryLabel)
                <p class="field-hint finding-category">{{ $findingCategoryLabel }}</p>
            @endif
            <h4>{{ $finding->title }}</h4>
        </div>
        <span class="badge {{ in_array($finding->severity, ['critical', 'high', 'medium'], true) ? 'badge-warning' : 'badge-neutral' }}">{{ __('ui.severity.'.$finding->severity) }}</span>
    </div>
    <dl>
        <dt>{{ __('ui.expected') }}</dt>
        <dd>{{ $finding->expected }}</dd>
        <dt>{{ __('ui.observed') }}</dt>
        <dd>{{ $finding->actual }}</dd>
        @foreach ($findingFacts as $field => $value)
            <dt>{{ __('run-results.finding.'.$field) }}</dt>
            <dd>{{ $value }}</dd>
        @endforeach
    </dl>
    @if (is_string($findingRule))
        <p class="field-hint finding-location">{{ __('qa-sectors.rule') }} <code>{{ $findingRule }}</code></p>
    @endif
    @if (is_string($evidence['path'] ?? null))
        <p class="field-hint finding-location">
            {{ __('ui.audit.location') }}
            <code>{{ $evidence['path'] }}{{ is_int($line = $evidence['line'] ?? null) ? ':'.$line : '' }}</code>
            @if ($sourceUrl)
                · <a class="text-link" href="{{ $sourceUrl }}" target="_blank" rel="noopener noreferrer">{{ __('ui.audit.view_source_github') }}</a>
            @endif
        </p>
    @elseif (is_string($evidence['url'] ?? null))
        <p class="field-hint finding-location">{{ __('ui.audit.location') }} <code>{{ $evidence['url'] }}</code></p>
    @endif

    @if ($codeSnippet)
        <div class="finding-evidence-block">
            <p class="field-hint">{{ __('ui.audit.code_evidence') }} · L{{ $codeSnippet['start_line'] }}–L{{ $codeSnippet['end_line'] }}</p>
            <pre class="finding-snippet"><code>{{ $codeSnippet['code'] }}</code></pre>
        </div>
    @endif

    @if ($observedHeaders !== [])
        <div class="finding-evidence-block">
            <p class="field-hint">{{ __('ui.audit.observed_headers') }}</p>
            <pre class="finding-snippet"><code>@foreach ($observedHeaders as $hName => $hVal){{ $hName }}: {{ is_string($hVal) && $hVal !== '' ? $hVal : 'missing' }}
@endforeach</code></pre>
        </div>
    @endif

    @if ($domSamples !== [])
        <div class="finding-evidence-block">
            <p class="field-hint">{{ __('ui.audit.observed_elements') }}</p>
            <ul class="finding-sample-list">
                @foreach ($domSamples as $sample)
                    <li>
                        <code>{{ $sample['selector'] ?? 'element' }}</code>
                        @if (isset($sample['ratio'], $sample['required_ratio']))
                            — contrast {{ $sample['ratio'] }}:1 (requires {{ $sample['required_ratio'] }}:1, {{ $sample['color'] ?? '' }} on {{ $sample['background'] ?? '' }})
                        @elseif (isset($sample['width'], $sample['viewport_width']))
                            — {{ $sample['width'] }}px wide inside {{ $sample['viewport_width'] }}px viewport
                        @endif
                        @if (is_string($sample['text'] ?? null) && trim($sample['text']) !== '')
                            “{{ $sample['text'] }}”
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($reproSteps !== [])
        <details class="evidence-details">
            <summary>{{ __('ui.audit.reproduction_steps') }} ({{ count($reproSteps) }})</summary>
            <ol class="finding-repro-list">
                @foreach ($reproSteps as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </details>
    @endif

    @if ($rootCause)
        <div class="finding-remediation">
            <h5>{{ __('ui.audit.root_cause') }}</h5>
            <p>{{ $rootCause }}</p>
        </div>
    @endif

    @if ($hasScreenshot)
        <div class="finding-evidence-block finding-screenshot-box">
            <a class="finding-screenshot-link" href="{{ route('runs.evidence', [$run, $screenshotArtifact]) }}" target="_blank" rel="noopener noreferrer">
                <img class="finding-screenshot-thumb" src="{{ route('runs.evidence', [$run, $screenshotArtifact]) }}" alt="{{ $finding->title }}" loading="lazy" />
                <span class="text-link">
                    <x-icon name="image" />
                    {{ __('ui.view_screenshot') }}
                </span>
            </a>
        </div>
    @endif

    @if (is_string($evidence['remediation'] ?? null))
        <div class="finding-remediation">
            <h5>{{ __('ui.audit.remediation') }}</h5>
            <p>{{ $evidence['remediation'] }}</p>
        </div>
    @endif
    @if (is_string($evidence['suggested_change'] ?? null) || is_string($evidence['suggested_code_fix'] ?? null))
        <details class="evidence-details">
            <summary>{{ __('ui.audit.suggested_change') }}</summary>
            <pre>{{ $evidence['suggested_change'] ?? $evidence['suggested_code_fix'] }}</pre>
        </details>
    @endif

    <div class="finding-evidence-footer">
        @if ($references !== [])
            <div class="finding-references">
                <span class="field-hint">{{ __('ui.audit.references') }}</span>
                <div class="finding-reference-links">
                    @foreach ($references as $ref)
                        <a class="text-link" href="{{ $ref['url'] }}" target="_blank" rel="noopener noreferrer">{{ $ref['label'] }}</a>
                    @endforeach
                </div>
            </div>
        @endif
        @if ($findingSectorLabel)
            <button class="text-link" type="button" wire:click="useFindingForGuidance({{ $finding->id }})" wire:loading.attr="disabled" wire:target="useFindingForGuidance">{{ __('qa-sectors.use_guidance') }}</button>
        @endif
    </div>
</article>
