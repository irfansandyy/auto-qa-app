@php
    $rawFeed = $run->report['agent_feed'] ?? ($run->report['progress']['feed'] ?? []);
    $feed = is_array($rawFeed)
        ? array_values(array_filter($rawFeed, 'is_array'))
        : [];
    $formatAgentDuration = static function (array $item): ?string {
        $ms = is_int($item['duration_ms'] ?? null) ? $item['duration_ms'] : null;
        if ($ms === null) {
            return null;
        }
        if ($ms < 1000) {
            return number_format($ms / 1000, 1).'s';
        }
        $seconds = (int) round($ms / 1000);
        $minutes = intdiv($seconds, 60);
        $rem = $seconds % 60;

        return $minutes > 0 ? sprintf('%dm %02ds', $minutes, $rem) : $seconds.'s';
    };
    $totalReasoningMs = array_reduce(
        $feed,
        static fn (int $carry, array $item): int => $carry + (($item['kind'] ?? null) === 'thinking' && is_int($item['duration_ms'] ?? null) ? $item['duration_ms'] : 0),
        0,
    );
    $reasoningSummary = $totalReasoningMs >= 1000
        ? (intdiv((int) round($totalReasoningMs / 1000), 60) > 0
            ? sprintf('%dm %02ds', intdiv((int) round($totalReasoningMs / 1000), 60), ((int) round($totalReasoningMs / 1000)) % 60)
            : ((int) round($totalReasoningMs / 1000)).'s')
        : null;
    $isLongFeed = count($feed) > 12;
    $latestThinkingWithBodyIndex = null;
    $expandableThoughtIndices = [];
    foreach ($feed as $idx => $entry) {
        if (($entry['kind'] ?? 'tool') !== 'thinking') {
            continue;
        }
        $entryHasThought = is_string($entry['thought'] ?? null) && trim($entry['thought']) !== '';
        $entryHasResponse = is_string($entry['response'] ?? null) && trim($entry['response']) !== '';
        if ($entryHasThought || $entryHasResponse) {
            $latestThinkingWithBodyIndex = $idx;
            $expandableThoughtIndices[] = $idx;
        }
    }
    $expandableThoughtCount = count($expandableThoughtIndices);
    $allExpandedByDefault = $expandableThoughtCount > 0 && collect($expandableThoughtIndices)->every(
        static fn (int $idx): bool => ! $isLongFeed || $idx === $latestThinkingWithBodyIndex || ($feed[$idx]['status'] ?? 'done') === 'error',
    );
    $detailClassFor = static function (string $status, ?string $detail): string {
        if ($status === 'error') {
            return 'agent-item-detail agent-item-detail-error';
        }
        if ($detail !== null && preg_match('/\b(?:503|busy|rate limit|daily limit|quota|switching|retrying|trying next|loop|limit reached|fallback)\b/i', $detail) === 1) {
            return 'agent-item-detail agent-item-detail-warning';
        }

        return 'agent-item-detail';
    };
@endphp

@if ($feed !== [])
    <section class="finding-section agent-trace-panel agent-trace-details" aria-labelledby="agent-activity-heading" x-data="traceStaticActivity()" @toggle.capture="sync()">
        <div class="agent-trace-header">
            <h3 id="agent-activity-heading" class="agent-trace-heading">
                <x-icon name="guidance-stars" class="agent-summary-icon" />
                <span>{{ __('ui.run_progress.agent.heading') }}</span>
            </h3>
            <div class="agent-trace-controls">
                <span class="rule-summary-counts">
                    {{ trans_choice('ui.run_progress.agent.actions_count', count($feed), ['count' => count($feed)]) }}@if ($reasoningSummary) · {{ __('ui.run_progress.agent.reasoning_time', ['duration' => $reasoningSummary]) }}@endif
                </span>
                @if ($expandableThoughtCount > 0)
                    <button
                        type="button"
                        class="button button-secondary button-compact agent-trace-toggle-all"
                        aria-expanded="{{ $allExpandedByDefault ? 'true' : 'false' }}"
                        :aria-expanded="allExpanded ? 'true' : 'false'"
                        @click="toggleAll()"
                        x-text="allExpanded ? @js(__('ui.run_progress.agent.collapse_all')) : @js(__('ui.run_progress.agent.expand_all'))">
                        {{ $allExpandedByDefault ? __('ui.run_progress.agent.collapse_all') : __('ui.run_progress.agent.expand_all') }}
                    </button>
                @endif
            </div>
        </div>

        <ol class="agent-stream-list agent-stream-static">
            @foreach ($feed as $index => $item)
                @php
                    $kind = $item['kind'] ?? 'tool';
                    $status = $item['status'] ?? 'done';
                    $duration = $formatAgentDuration($item);
                    $hasThought = is_string($item['thought'] ?? null) && trim($item['thought']) !== '';
                    $hasResponse = is_string($item['response'] ?? null) && trim($item['response']) !== '';
                    $hasBody = $hasThought || $hasResponse;
                    $detail = is_string($item['detail'] ?? null) && trim($item['detail']) !== '' ? trim($item['detail']) : null;
                    $detailClass = $detailClassFor($status, $detail);
                    $openByDefault = ! $isLongFeed || $index === $latestThinkingWithBodyIndex || $status === 'error';
                @endphp
                <li class="agent-item" data-kind="{{ $kind }}" data-status="{{ $status }}">
                    <div class="agent-item-icon" aria-hidden="true">
                        @if ($kind === 'thinking')
                            <x-icon name="guidance-stars" class="agent-status-icon agent-icon-thought" />
                        @elseif ($status === 'error')
                            <x-icon name="error" class="agent-status-icon agent-icon-error" />
                        @else
                            <x-icon name="check" class="agent-status-icon agent-icon-done" />
                        @endif
                    </div>

                    <div class="agent-item-content">
                        @if ($kind === 'thinking')
                            @if ($hasBody)
                                <details class="agent-thought-static"{{ $openByDefault ? ' open' : '' }}>
                                    <summary class="agent-thought-toggle">
                                        <span class="agent-thought-label">
                                            {{ $duration ? __('ui.run_progress.agent.thought_for', ['duration' => $duration]) : ($item['title'] ?? __('ui.run_progress.agent.thinking')) }}
                                        </span>
                                        @if (is_string($item['model'] ?? null) && $item['model'] !== '')
                                            <code class="agent-model-chip">{{ $item['model'] }}</code>
                                        @endif
                                        @if ($detail !== null)
                                            <span class="{{ $detailClass }}">{{ $detail }}</span>
                                        @endif
                                        <x-icon name="expand-more" class="agent-chevron" />
                                    </summary>
                                    @if ($hasThought)
                                        <div class="agent-thought-body agent-md">{!! \App\Support\SafeMarkdown::toHtml($item['thought']) !!}</div>
                                    @endif
                                    @if ($hasResponse)
                                        <div class="agent-response-body agent-md">
                                            <div class="agent-response-label">{{ __('ui.run_progress.agent.response_label') }}</div>
                                            {!! \App\Support\SafeMarkdown::toHtml($item['response']) !!}
                                        </div>
                                    @endif
                                </details>
                            @else
                                <div class="agent-thought-row">
                                    <span class="agent-thought-label">
                                        {{ $duration ? __('ui.run_progress.agent.thought_for', ['duration' => $duration]) : ($item['title'] ?? __('ui.run_progress.agent.thinking')) }}
                                    </span>
                                    @if (is_string($item['model'] ?? null) && $item['model'] !== '')
                                        <code class="agent-model-chip">{{ $item['model'] }}</code>
                                    @endif
                                    @if ($detail !== null)
                                        <span class="{{ $detailClass }}">{{ $detail }}</span>
                                    @endif
                                </div>
                            @endif
                        @else
                            <div class="agent-tool-row">
                                <div class="agent-tool-main">
                                    <span class="agent-tool-title">{{ $item['title'] ?? '' }}</span>
                                    @if (is_string($item['target'] ?? null) && $item['target'] !== '')
                                        <code class="agent-target" title="{{ $item['target'] }}">{{ $item['target'] }}</code>
                                    @endif
                                </div>
                                <div class="agent-item-meta">
                                    @if ($detail !== null)
                                        <span class="{{ $detailClass }}">{{ $detail }}</span>
                                    @endif
                                    @if ($duration)
                                        <span class="agent-duration">{{ $duration }}</span>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </section>
@endif
