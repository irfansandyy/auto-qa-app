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
@endphp

@if ($feed !== [])
    <section class="finding-section agent-trace-panel agent-trace-details" aria-labelledby="agent-activity-heading">
        <div class="agent-trace-header">
            <h3 id="agent-activity-heading" class="agent-trace-heading">
                <x-icon name="guidance-stars" class="agent-summary-icon" />
                <span>{{ __('ui.run_progress.agent.heading') }}</span>
            </h3>
            <span class="rule-summary-counts">
                {{ trans_choice('ui.run_progress.agent.actions_count', count($feed), ['count' => count($feed)]) }}@if ($reasoningSummary) · {{ __('ui.run_progress.agent.reasoning_time', ['duration' => $reasoningSummary]) }}@endif
            </span>
        </div>

        <ol class="agent-stream-list agent-stream-static">
            @foreach ($feed as $item)
                @php
                    $kind = $item['kind'] ?? 'tool';
                    $status = $item['status'] ?? 'done';
                    $duration = $formatAgentDuration($item);
                    $hasThought = is_string($item['thought'] ?? null) && trim($item['thought']) !== '';
                    $hasResponse = is_string($item['response'] ?? null) && trim($item['response']) !== '';
                    $hasBody = $hasThought || $hasResponse;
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
                            <details class="agent-thought-static" open>
                                <summary class="agent-thought-toggle">
                                    <span class="agent-thought-label">
                                        {{ $duration ? __('ui.run_progress.agent.thought_for', ['duration' => $duration]) : ($item['title'] ?? __('ui.run_progress.agent.thinking')) }}
                                    </span>
                                    @if (is_string($item['model'] ?? null) && $item['model'] !== '')
                                        <code class="agent-model-chip">{{ $item['model'] }}</code>
                                    @endif
                                    @if ($status === 'error' && is_string($item['detail'] ?? null) && $item['detail'] !== '')
                                        <span class="agent-item-detail agent-item-detail-error">{{ $item['detail'] }}</span>
                                    @endif
                                    @if ($hasBody)
                                        <x-icon name="expand-more" class="agent-chevron" />
                                    @endif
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
                            <div class="agent-tool-row">
                                <div class="agent-tool-main">
                                    <span class="agent-tool-title">{{ $item['title'] ?? '' }}</span>
                                    @if (is_string($item['target'] ?? null) && $item['target'] !== '')
                                        <code class="agent-target" title="{{ $item['target'] }}">{{ $item['target'] }}</code>
                                    @endif
                                </div>
                                <div class="agent-item-meta">
                                    @if (is_string($item['detail'] ?? null) && $item['detail'] !== '')
                                        <span class="agent-item-detail {{ $status === 'error' ? 'agent-item-detail-error' : '' }}">{{ $item['detail'] }}</span>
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
