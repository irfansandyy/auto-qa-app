@props([
    'key',
    'title',
    'headingId',
    'sectionId' => null,
    'icon' => null,
    'summary' => null,
    'defaultCollapsed' => false,
])

@php
    $hasActions = isset($actions) && trim((string) $actions) !== '';
    $hasMeta = isset($meta) && trim((string) $meta) !== '';
@endphp

<section
    @if ($sectionId) id="{{ $sectionId }}" @endif
    {{ $attributes->class(['finding-section', 'run-collapsible-section']) }}
    data-run-section="{{ $key }}"
    @if ($defaultCollapsed) data-default-collapsed="true" @endif
    data-collapsed="{{ $defaultCollapsed ? 'true' : 'false' }}"
    :data-collapsed="isCollapsed(@js($key), @js($defaultCollapsed)) ? 'true' : 'false'"
    aria-labelledby="{{ $headingId }}">
    <div class="run-section-header">
        <h3 id="{{ $headingId }}" class="run-section-heading">
            <button
                type="button"
                class="run-section-toggle"
                aria-expanded="{{ $defaultCollapsed ? 'false' : 'true' }}"
                :aria-expanded="isCollapsed(@js($key), @js($defaultCollapsed)) ? 'false' : 'true'"
                x-on:click="toggle(@js($key), @js($defaultCollapsed))">
                @if ($icon)
                    <x-icon :name="$icon" class="agent-summary-icon" />
                @endif
                <span class="run-section-title">{{ $title }}</span>
                @if (filled($summary))
                    <span class="run-section-meta">{{ $summary }}</span>
                @endif
                @if ($hasMeta)
                    <span class="run-section-meta">{{ $meta }}</span>
                @endif
                @if (! $hasActions)
                    <x-icon name="expand-more" class="dropdown-indicator run-section-chevron" />
                @endif
            </button>
        </h3>
        @if ($hasActions)
            <div class="run-section-actions">{{ $actions }}</div>
            <button
                type="button"
                class="run-section-chevron-trigger"
                tabindex="-1"
                aria-hidden="true"
                x-on:click="toggle(@js($key), @js($defaultCollapsed))">
                <x-icon name="expand-more" class="dropdown-indicator run-section-chevron" />
            </button>
        @endif
    </div>
    <div
        class="run-section-body"
        data-run-section-body="{{ $key }}"
        @if ($defaultCollapsed) hidden="until-found" @endif
        :hidden="isCollapsed(@js($key), @js($defaultCollapsed)) ? 'until-found' : false"
        x-on:beforematch="expand(@js($key))">
        {{ $slot }}
    </div>
</section>
