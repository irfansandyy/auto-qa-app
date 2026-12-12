@props([
    'key',
    'title',
    'headingId',
    'sectionId' => null,
    'icon' => null,
    'summary' => null,
])

<section
    @if ($sectionId) id="{{ $sectionId }}" @endif
    {{ $attributes->class(['finding-section', 'run-collapsible-section']) }}
    data-run-section="{{ $key }}"
    :data-collapsed="isCollapsed(@js($key)) ? 'true' : 'false'"
    aria-labelledby="{{ $headingId }}">
    <div class="run-section-header">
        <h3 id="{{ $headingId }}" class="run-section-heading">
            <button
                type="button"
                class="run-section-toggle"
                aria-expanded="true"
                :aria-expanded="isCollapsed(@js($key)) ? 'false' : 'true'"
                x-on:click="toggle(@js($key))">
                <x-icon name="expand-more" class="run-section-chevron" />
                @if ($icon)
                    <x-icon :name="$icon" class="agent-summary-icon" />
                @endif
                <span class="run-section-title">{{ $title }}</span>
                @if (filled($summary))
                    <span class="run-section-meta">{{ $summary }}</span>
                @endif
            </button>
        </h3>
        @if (isset($actions) && trim((string) $actions) !== '')
            <div class="run-section-actions">{{ $actions }}</div>
        @endif
    </div>
    <div
        class="run-section-body"
        data-run-section-body="{{ $key }}"
        :hidden="isCollapsed(@js($key)) ? 'until-found' : false"
        x-on:beforematch="expand(@js($key))">
        {{ $slot }}
    </div>
</section>
