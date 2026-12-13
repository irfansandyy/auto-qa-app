@php
    $comparison = $run->verification['visual_comparison'] ?? [];
    $before = $comparison['before'] ?? null;
    $after = $comparison['after'] ?? null;
@endphp

@if (is_string($before) && is_string($after)
    && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $before)
    && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $after))
    <x-run-section
        key="visual-comparison"
        :title="__('repair-comparison.title')"
        heading-id="repair-comparison-heading"
        class="repair-comparison">
        <p>{{ __('repair-comparison.description') }}</p>
        <div class="repair-comparison-grid">
            @foreach (['before' => $before, 'after' => $after] as $stage => $image)
                <figure>
                    <figcaption>{{ __('repair-comparison.'.$stage) }}</figcaption>
                    <a href="{{ route('runs.evidence', [$run, $image]) }}">
                        <img src="{{ route('runs.evidence', [$run, $image]) }}" alt="{{ __('repair-comparison.'.$stage.'_alt') }}" loading="lazy" decoding="async">
                    </a>
                </figure>
            @endforeach
        </div>
    </x-run-section>
@endif
