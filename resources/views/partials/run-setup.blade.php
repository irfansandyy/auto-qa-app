<form id="qa-run-setup" wire:key="run-setup-{{ $project->id }}" class="run-setup" autocomplete="off"
    x-data="traceRunSetup(@js(auth()->id()), @js($project->id), @js($runPreferencesVersion))"
    x-on:qa-run-queued.window="queued"
    x-on:run-setup-saved.window="saved = true"
    x-on:input="edited"
    x-on:click.window.capture="beforeNavigation"
    x-on:submit.prevent="launch">
    @error('runSetup') <p class="notice notice-warning" role="alert">{{ $message }}</p> @enderror
    <fieldset class="policy-field run-mode" @unless($canFixProject) aria-describedby="run-fix-availability" @endunless>
        <legend>{{ __('qa-workflow.run_mode') }}</legend>
        <div class="run-mode-options">
            <label class="policy-option">
                <input type="radio" name="qa-run-mode" wire:model="runMode" data-run-preference value="checks_only">
                <span>{{ __('qa-workflow.checks_only') }}</span>
            </label>
            <label class="policy-option">
                <input type="radio" name="qa-run-mode" wire:model="runMode" data-run-preference value="check_and_fix" @disabled(! $canFixProject)>
                <span>{{ __('qa-workflow.check_and_fix') }}</span>
            </label>
        </div>
        @unless ($canFixProject)
            <p class="field-hint" id="run-fix-availability">{{ __('qa-workflow.repair_requires_project') }}
                <a class="inline-link" href="{{ route('projects.workspace', [$project, 'runs', 'setup' => 'repository']) }}">{{ __('dashboard-panels.project.settings') }}</a>
            </p>
        @endunless
        @error('runMode') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </fieldset>

    @if ($canFixProject && $runMode === 'check_and_fix')
        <div class="field run-publication">
            <label for="run-publication">{{ __('qa-workflow.publication') }}</label>
            <select id="run-publication" wire:model.live="publicationMode" data-run-preference>
                @foreach (\App\Models\QaRun::PUBLICATION_MODES as $mode)
                    <option value="{{ $mode }}">{{ __('qa-workflow.publication_modes.'.$mode) }}</option>
                @endforeach
            </select>
            @if (is_string($publicationMode) && in_array($publicationMode, \App\Models\QaRun::PUBLICATION_MODES, true))
                <p class="field-hint">{{ __('qa-workflow.publication_help.'.$publicationMode) }}</p>
            @endif

            @if ($needsPublicationGrant)
                <p class="field-hint">{{ __('qa-workflow.publication_needs_access') }}
                    <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#github-connection">{{ __('dashboard-panels.github.account_settings') }}</a>
                </p>
            @endif
            @error('publicationMode') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        </div>
    @endif

    <div class="run-scope-summary">
        <p class="field-hint">{{ trans_choice('qa-workflow.focus_count', count($runSectors)) }}</p>
        <a class="text-link" href="{{ route('projects.workspace', [$project, 'rules']) }}">{{ __('qa-workflow.edit_focus') }}</a>
    </div>

    <div class="field run-publication">
        <label for="review-depth">{{ __('qa-workflow.review_depth') }}</label>
        <select id="review-depth" wire:model="reviewDepth" data-run-preference>
            @foreach (\App\Models\QaRun::REVIEW_DEPTHS as $depth)
                <option value="{{ $depth }}">{{ __('qa-workflow.review_depths.'.$depth) }}</option>
            @endforeach
        </select>

        @error('reviewDepth') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div class="field run-guidance" x-on:qa-guidance-filled.window="$nextTick(() => $el.querySelector('textarea').focus())">
        <div class="guidance-heading">
            <label for="run-guidance">{{ __('ui.run_guidance') }} <span class="optional">{{ __('ui.optional') }}</span></label>
            <button class="button button-secondary guidance-generate" type="button" wire:click="generateRunGuidance" wire:loading.attr="disabled" wire:target="generateRunGuidance" x-bind:disabled="$wire.runGuidance.trim().length > 0">
                <x-icon name="guidance-stars" />
                {{ __('workspace.generate_guidance') }}
            </button>
        </div>
        <textarea id="run-guidance" x-ref="guidance" x-bind:value="$wire.runGuidance" data-run-preference rows="3" maxlength="1000" @error('runGuidance') aria-describedby="run-guidance-error" @enderror @error('runGuidance') aria-invalid="true" @enderror placeholder="{{ __('ui.run_guidance_placeholder') }}"></textarea>
        @error('runGuidance') <p id="run-guidance-error" class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>

    @include('partials.website-test-account')
    <div class="run-preference-actions">
        @error('runSetup')
            <button type="button" class="button button-secondary" x-on:click="dirty = true; save()">{{ __('preferences.save') }}</button>
        @enderror
        <span class="field-hint" role="status" x-cloak x-show="saved">{{ __('qa-workflow.setup_saved') }}</span>
        <button class="button button-quiet" type="button" wire:click="resetRunSetup" wire:confirm="{{ __('qa-workflow.confirm_reset_setup') }}">{{ __('qa-workflow.reset_setup') }}</button>
    </div>
</form>
