@php
    $progress = $run->progressSummary();
    $labels = [
        'thinking' => __('ui.run_progress.agent.thinking'),
        'thoughtFor' => __('ui.run_progress.agent.thought_for'),
        'waiting' => __('ui.run_progress.agent.waiting'),
        'actionsCount' => __('ui.run_progress.agent.actions_count'),
        'steps' => __('ui.run_progress.steps'),
        'pages' => __('ui.run_progress.pages'),
        'files' => __('ui.run_progress.files'),
        'findings' => __('ui.run_progress.findings'),
    ];
@endphp

<section
    class="run-progress-panel"
    wire:key="run-live-progress-{{ $run->id }}"
    wire:ignore
    aria-live="polite"
    aria-label="{{ __('ui.run_progress.heading') }}"
    x-data="traceAgentStream({
        endpoint: @js(route('runs.activity', $run)),
        initialProgress: @js($progress),
        active: true,
        labels: @js($labels),
    })">
    <div class="run-progress-header">
        <div class="run-progress-activity-group">
            <span class="run-progress-dot" aria-hidden="true"></span>
            <p class="run-progress-activity" x-text="progress.activity || @js($progress['activity'])">{{ $progress['activity'] }}</p>
        </div>
        <div class="run-progress-timing">
            <span class="run-progress-elapsed"
                x-data="traceElapsedTimer(@js($progress['started_at_iso']))"
                aria-label="{{ __('ui.run_progress.elapsed') }}"
                x-text="formatted">00:00</span>
            <span class="field-hint"
                x-text="progress.estimate?.label || @js($progress['estimate']['label'])"
                :title="progress.estimate?.basis || @js($progress['estimate']['basis'])"
                title="{{ $progress['estimate']['basis'] }}">{{ $progress['estimate']['label'] }}</span>
        </div>
    </div>

    <div class="run-progress-track"
        role="progressbar"
        aria-label="{{ __('ui.run_progress.heading') }}"
        aria-valuenow="{{ $progress['percent'] }}"
        :aria-valuenow="progress.percent ?? {{ $progress['percent'] }}"
        aria-valuemin="0"
        aria-valuemax="100">
        <div class="run-progress-fill"
            style="width: {{ $progress['percent'] }}%"
            :style="`width: ${progress.percent ?? {{ $progress['percent'] }}}%`"></div>
    </div>

    <ol class="run-stepper">
        @foreach ($progress['stages'] as $index => $stage)
            <li data-stage-state="{{ $stage['state'] }}"
                :data-stage-state="progress.stages?.[{{ $index }}]?.state ?? @js($stage['state'])"
                wire:key="run-stage-{{ $run->id }}-{{ $stage['key'] }}">
                <span class="run-stage-state-icon"
                    x-show="(progress.stages?.[{{ $index }}]?.state ?? @js($stage['state'])) === 'done'"
                    @if ($stage['state'] !== 'done') x-cloak @endif><x-icon name="check" class="run-stage-icon" /></span>
                <span class="run-stage-marker"
                    aria-hidden="true"
                    x-show="(progress.stages?.[{{ $index }}]?.state ?? @js($stage['state'])) !== 'done'"
                    @if ($stage['state'] === 'done') x-cloak @endif></span>
                <span>{{ $stage['label'] }}</span>
            </li>
        @endforeach
    </ol>

    <div class="run-progress-metrics"
        x-show="(progress.steps_count ?? 0) > 0 || (progress.pages_audited ?? 0) > 0 || (progress.files_audited ?? 0) > 0 || (progress.findings_count ?? 0) > 0"
        @if ($progress['steps_count'] === 0 && $progress['pages_audited'] === 0 && $progress['files_audited'] === 0 && $progress['findings_count'] === 0) x-cloak @endif>
        <span x-show="(progress.steps_count ?? 0) > 0"
            x-text="metricLabel('steps', progress.steps_count ?? 0)"
            @if ($progress['steps_count'] === 0) x-cloak @endif>{{ $progress['steps_count'] > 0 ? trans_choice('ui.run_progress.steps', $progress['steps_count'], ['count' => $progress['steps_count']]) : '' }}</span>
        <span x-show="(progress.pages_audited ?? 0) > 0"
            x-text="metricLabel('pages', progress.pages_audited ?? 0)"
            @if ($progress['pages_audited'] === 0) x-cloak @endif>{{ $progress['pages_audited'] > 0 ? trans_choice('ui.run_progress.pages', $progress['pages_audited'], ['count' => $progress['pages_audited']]) : '' }}</span>
        <span x-show="(progress.files_audited ?? 0) > 0"
            x-text="metricLabel('files', progress.files_audited ?? 0)"
            @if ($progress['files_audited'] === 0) x-cloak @endif>{{ $progress['files_audited'] > 0 ? trans_choice('ui.run_progress.files', $progress['files_audited'], ['count' => $progress['files_audited']]) : '' }}</span>
        <span x-show="(progress.findings_count ?? 0) > 0"
            x-text="metricLabel('findings', progress.findings_count ?? 0)"
            @if ($progress['findings_count'] === 0) x-cloak @endif>{{ $progress['findings_count'] > 0 ? trans_choice('ui.run_progress.findings', $progress['findings_count'], ['count' => $progress['findings_count']]) : '' }}</span>
    </div>

    <div class="agent-stream" aria-label="{{ __('ui.run_progress.agent.heading') }}">
        <div class="agent-stream-header">
            <span class="agent-stream-title">{{ __('ui.run_progress.agent.heading') }}</span>
            <div class="agent-stream-meta">
                <code class="agent-model-chip" x-show="activeModel()" x-text="activeModel()" x-cloak></code>
                <span class="field-hint" x-show="feed().length > 0" x-text="metricLabel('actionsCount', feed().length)" x-cloak></span>
            </div>
        </div>

        <p class="agent-waiting" x-show="feed().length === 0">{{ __('ui.run_progress.agent.waiting') }}</p>

        <ol class="agent-stream-list" x-ref="streamList" x-show="feed().length > 0" @scroll.passive="onListScroll" x-cloak>
            <template x-for="item in feed()" :key="item.id">
                <li class="agent-item" :data-kind="item.kind" :data-status="item.status">
                    <div class="agent-item-icon" aria-hidden="true">
                        <span class="agent-pulse-dot" x-show="item.status === 'running'"></span>
                        <x-icon name="guidance-stars" class="agent-status-icon agent-icon-thought" x-show="item.kind === 'thinking' && item.status !== 'running'" />
                        <x-icon name="check" class="agent-status-icon agent-icon-done" x-show="item.kind !== 'thinking' && item.status === 'done'" />
                        <x-icon name="error" class="agent-status-icon agent-icon-error" x-show="item.kind !== 'thinking' && item.status === 'error'" />
                    </div>

                    <div class="agent-item-content">
                        <template x-if="item.kind === 'thinking'">
                            <div class="agent-thought-block">
                                <template x-if="item.thought || item.response">
                                    <div class="agent-thought-block">
                                        <button
                                            type="button"
                                            class="agent-thought-toggle"
                                            :aria-expanded="isExpanded(item) ? 'true' : 'false'"
                                            @click="toggleThought(item)">
                                            <span class="agent-thought-label" x-text="thoughtHeading(item)"></span>
                                            <code class="agent-model-chip" x-show="item.model" x-text="item.model"></code>
                                            <span :class="detailClass(item)" x-show="item.detail" x-text="item.detail"></span>
                                            <span class="agent-duration" x-show="item.status === 'running' && formatDuration(item)" x-text="formatDuration(item)"></span>
                                            <x-icon name="expand-more" class="agent-chevron" />
                                        </button>

                                        <div class="agent-thought-body agent-md" x-show="isExpanded(item) && item.thought">
                                            <div class="agent-md-content" x-html="renderMarkdown(item.thought)"></div>
                                            <span class="agent-caret" x-show="item.status === 'running' && !item.response" aria-hidden="true"></span>
                                        </div>

                                        <div class="agent-response-body agent-md" x-show="isExpanded(item) && item.response">
                                            <div class="agent-response-label">{{ __('ui.run_progress.agent.response_label') }}</div>
                                            <div class="agent-md-content" x-html="renderMarkdown(item.response)"></div>
                                            <span class="agent-caret" x-show="item.status === 'running'" aria-hidden="true"></span>
                                        </div>
                                    </div>
                                </template>

                                <template x-if="!(item.thought || item.response)">
                                    <div class="agent-thought-row">
                                        <span class="agent-thought-label" x-text="thoughtHeading(item)"></span>
                                        <code class="agent-model-chip" x-show="item.model" x-text="item.model"></code>
                                        <span :class="detailClass(item)" x-show="item.detail" x-text="item.detail"></span>
                                        <span class="agent-duration" x-show="item.status === 'running' && formatDuration(item)" x-text="formatDuration(item)"></span>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <template x-if="item.kind !== 'thinking'">
                            <div class="agent-tool-row">
                                <div class="agent-tool-main">
                                    <span class="agent-tool-title" x-text="item.title"></span>
                                    <code class="agent-target" x-show="item.target" x-text="item.target" :title="item.target"></code>
                                </div>
                                <div class="agent-item-meta">
                                    <span :class="detailClass(item)" x-show="item.detail" x-text="item.detail"></span>
                                    <span class="agent-duration" x-show="formatDuration(item)" x-text="formatDuration(item)"></span>
                                </div>
                            </div>
                        </template>
                    </div>
                </li>
            </template>
        </ol>
    </div>
</section>
