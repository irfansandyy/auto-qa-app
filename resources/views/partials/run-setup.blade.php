<form id="qa-run-setup" class="run-setup" autocomplete="off"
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
                <span><strong>{{ __('qa-workflow.checks_only') }}</strong><span>{{ __('qa-workflow.checks_only_help') }}</span></span>
            </label>
            <label class="policy-option">
                <input type="radio" name="qa-run-mode" wire:model="runMode" data-run-preference value="check_and_fix" @disabled(! $canFixProject)>
                <span><strong>{{ __('qa-workflow.check_and_fix') }}</strong><span>{{ __('qa-workflow.check_and_fix_help') }}</span></span>
            </label>
        </div>
        @unless ($canFixProject)
            <p class="field-hint" id="run-fix-availability">{{ __('qa-workflow.repair_requires_project') }}
                <a class="inline-link" href="{{ route('projects.workspace', [$project, 'runs', 'setup' => 'repository']) }}">{{ __('dashboard-panels.project.settings') }}</a>
            </p>
        @endunless
        @error('runMode') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </fieldset>

    @if ($canFixProject && $runMode === 'check_and_fix' && $project->repair_policy === 'suggest_only')
        <p class="field-hint">{{ __('ui.suggest_only_description') }}</p>
    @elseif ($canFixProject && $runMode === 'check_and_fix')
        <div class="field run-publication">
            <label for="run-publication">{{ __('qa-workflow.publication') }}</label>
            <select id="run-publication" wire:model="publicationMode" data-run-preference aria-describedby="publication-help">
                @foreach (\App\Models\QaRun::PUBLICATION_MODES as $mode)
                    <option value="{{ $mode }}">{{ __('qa-workflow.publication_modes.'.$mode) }}</option>
                @endforeach
            </select>
            <p id="publication-help" class="field-hint">{{ __('qa-workflow.publication_help.'.$publicationMode) }}</p>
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
        <select id="review-depth" wire:model="reviewDepth" data-run-preference aria-describedby="review-depth-help">
            @foreach (\App\Models\QaRun::REVIEW_DEPTHS as $depth)
                <option value="{{ $depth }}">{{ __('qa-workflow.review_depths.'.$depth) }}</option>
            @endforeach
        </select>
        <p id="review-depth-help" class="field-hint">{{ __('qa-workflow.review_depth_help.'.$reviewDepth) }}</p>
        @error('reviewDepth') <p class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div class="field run-guidance" x-data x-on:qa-guidance-filled.window="$nextTick(() => $el.querySelector('textarea').focus())">
        <div class="guidance-heading">
            <label for="run-guidance">{{ __('ui.run_guidance') }} <span class="optional">{{ __('ui.optional') }}</span></label>
            <button class="button button-secondary guidance-generate" type="button" wire:click="generateRunGuidance" wire:loading.attr="disabled" wire:target="generateRunGuidance" x-bind:disabled="$wire.runGuidance.trim().length > 0">
                <x-icon name="guidance-stars" />
                {{ __('workspace.generate_guidance') }}
            </button>
        </div>
        <textarea id="run-guidance" wire:model="runGuidance" data-run-preference rows="3" maxlength="1000" aria-describedby="run-guidance-hint @error('runGuidance') run-guidance-error @enderror" @error('runGuidance') aria-invalid="true" @enderror placeholder="{{ __('ui.run_guidance_placeholder') }}"></textarea>
        <p id="run-guidance-hint" class="field-hint">{{ __('dashboard-panels.runs.guidance_help') }}</p>
        @error('runGuidance') <p id="run-guidance-error" class="field-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <details class="advanced-fields qa-test-account" wire:ignore.self
        @if ($errors->has('testEmail') || $errors->has('testPassword') || $errors->has('allowTestWrites')) open @endif>
        <summary aria-describedby="qa-test-account-help">
            <x-icon name="assignment" />
            <span>{{ __('qa-workflow.test_account') }} <span class="optional">{{ __('ui.optional') }}</span></span>
            <x-icon name="expand-more" class="dropdown-indicator" />
        </summary>
        <div class="form-stack">
            <p class="field-hint" id="qa-test-account-help">{{ __('qa-workflow.test_account_help') }}</p>
            <div class="field">
                <label for="qa-test-email">{{ __('qa-workflow.test_email') }}</label>
                <input id="qa-test-email" x-ref="testEmail" type="email" maxlength="254" @error('testEmail') aria-invalid="true" aria-describedby="qa-test-email-error" @enderror>
                @error('testEmail') <p class="field-error" id="qa-test-email-error" role="alert" x-init="$el.closest('details').open = true">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label for="qa-test-password">{{ __('qa-workflow.test_password') }}</label>
                <input id="qa-test-password" x-ref="testPassword" type="password" autocomplete="new-password" maxlength="512" @error('testPassword') aria-invalid="true" aria-describedby="qa-test-password-error" @enderror>
                @error('testPassword') <p class="field-error" id="qa-test-password-error" role="alert" x-init="$el.closest('details').open = true">{{ $message }}</p> @enderror
            </div>
            <div class="form-stack">
                <p class="field-hint" id="qa-test-fields-help">{{ __('qa-workflow.test_fields_help') }}</p>
                <template x-for="field in fields" :key="field.id">
                    <div class="qa-test-field-row">
                        <div class="field">
                            <label :for="'qa-test-field-label-' + field.id">{{ __('qa-workflow.test_field_label') }}</label>
                            <input :id="'qa-test-field-label-' + field.id" x-model="field.label" maxlength="160">
                        </div>
                        <div class="field">
                            <label :for="'qa-test-field-value-' + field.id">{{ __('qa-workflow.test_field_value') }}</label>
                            <input :id="'qa-test-field-value-' + field.id" x-model="field.value" type="password" autocomplete="new-password" maxlength="512">
                        </div>
                        <button type="button" class="button button-secondary" x-on:click="fields = fields.filter(entry => entry.id !== field.id); $nextTick(() => $refs.addTestField.focus())">{{ __('qa-workflow.remove_test_field') }}</button>
                    </div>
                </template>
                <div>
                    <button type="button" class="button button-secondary" x-ref="addTestField" aria-describedby="qa-test-fields-help"
                        x-bind:disabled="fields.length >= {{ \App\Services\GuidedRunInput::MAX_EXTRA_FIELDS }}"
                        x-on:click="const id = nextFieldId++; fields.push({ id, label: '', value: '' }); $nextTick(() => document.getElementById('qa-test-field-label-' + id)?.focus())">{{ __('qa-workflow.add_test_field') }}</button>
                </div>
                @foreach ([...$errors->get('testFields'), ...array_merge([], ...array_values($errors->get('testFields.*')))] as $error)
                    <p class="field-error" role="alert" x-init="$el.closest('details').open = true">{{ $error }}</p>
                @endforeach
            </div>
            <label class="policy-option">
                <input type="checkbox" wire:model="allowTestWrites" aria-describedby="qa-test-writes-help">
                <span><strong>{{ __('qa-workflow.test_writes') }}</strong><span id="qa-test-writes-help">{{ __('qa-workflow.test_writes_help') }}</span></span>
            </label>
            @error('allowTestWrites') <p class="field-error" role="alert" x-init="$el.closest('details').open = true">{{ $message }}</p> @enderror
        </div>
    </details>
    <div class="run-preference-actions">
        @error('runSetup')
            <button type="button" class="button button-secondary" x-on:click="dirty = true; save()">{{ __('preferences.save') }}</button>
        @enderror
        <span class="field-hint" role="status" x-cloak x-show="saved">{{ __('qa-workflow.setup_saved') }}</span>
        <button class="button button-quiet" type="button" wire:click="resetRunSetup" wire:confirm="{{ __('qa-workflow.confirm_reset_setup') }}">{{ __('qa-workflow.reset_setup') }}</button>
    </div>
</form>
