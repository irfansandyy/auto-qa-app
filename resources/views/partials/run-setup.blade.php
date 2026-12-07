<div class="run-setup">
    <fieldset class="policy-field run-mode" @unless($canFixProject) aria-describedby="run-fix-availability" @endunless>
        <legend>{{ __('qa-workflow.run_mode') }}</legend>
        <div class="run-mode-options">
            <label class="policy-option">
                <input type="radio" name="qa-run-mode" wire:model.live="runMode" value="checks_only">
                <span><strong>{{ __('qa-workflow.checks_only') }}</strong><span>{{ __('qa-workflow.checks_only_help') }}</span></span>
            </label>
            <label class="policy-option">
                <input type="radio" name="qa-run-mode" wire:model.live="runMode" value="check_and_fix" @disabled(! $canFixProject)>
                <span><strong>{{ __('qa-workflow.check_and_fix') }}</strong><span>{{ __('qa-workflow.check_and_fix_help') }}</span></span>
            </label>
        </div>
        @unless ($canFixProject)
            <p class="field-hint" id="run-fix-availability">{{ __('qa-workflow.repair_requires_project') }}</p>
        @endunless
        @error('runMode') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </fieldset>

    @if ($canFixProject && $runMode === 'check_and_fix')
        <div class="field run-publication">
            <label for="run-publication">{{ __('qa-workflow.publication') }}</label>
            <select id="run-publication" wire:model.live="publicationMode" aria-describedby="publication-help">
                @foreach (\App\Models\QaRun::PUBLICATION_MODES as $mode)
                    <option value="{{ $mode }}">{{ __('qa-workflow.publication_modes.'.$mode) }}</option>
                @endforeach
            </select>
            <p id="publication-help" class="field-hint">{{ __('qa-workflow.publication_help.'.$publicationMode) }}</p>
            @error('publicationMode') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        </div>
    @endif

    <div class="run-scope-summary">
        <p class="field-hint">{{ trans_choice('qa-workflow.focus_count', count($runSectors)) }}</p>
        <button class="text-link" type="button" wire:click="setPanel('rules')">{{ __('qa-workflow.edit_focus') }}</button>
    </div>

    <div class="field run-guidance" x-data x-on:qa-guidance-filled.window="$nextTick(() => $el.querySelector('textarea').focus())">
        <div class="guidance-heading">
            <label for="run-guidance">{{ __('ui.run_guidance') }} <span class="optional">{{ __('ui.optional') }}</span></label>
            <button class="button button-secondary guidance-generate" type="button" wire:click="generateRunGuidance" wire:loading.attr="disabled" wire:target="generateRunGuidance" x-bind:disabled="$wire.runGuidance.trim().length > 0">
                <x-icon name="guidance-stars" />
                {{ __('workspace.generate_guidance') }}
            </button>
        </div>
        <textarea id="run-guidance" wire:model="runGuidance" rows="3" maxlength="1000" aria-describedby="run-guidance-hint @error('runGuidance') run-guidance-error @enderror" @error('runGuidance') aria-invalid="true" @enderror placeholder="{{ __('ui.run_guidance_placeholder') }}"></textarea>
        <p id="run-guidance-hint" class="field-hint">{{ __('dashboard-panels.runs.guidance_help') }}</p>
        @error('runGuidance') <p id="run-guidance-error" class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>
</div>
