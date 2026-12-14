<div aria-live="polite">
    @if ($brief)
        @include('partials.report-brief-text')
    @else
        <button type="button" class="text-link" wire:click="generate" wire:loading.attr="disabled">
            <span wire:loading.remove>{{ __('analytics.generate') }}</span>
            <span wire:loading>{{ __('analytics.loading') }}</span>
        </button>
        <p class="field-hint">{{ __('analytics.privacy') }}</p>
        @error('brief') <p role="alert">{{ $message }}</p> @enderror
    @endif
</div>
