<details class="advanced-fields qa-test-account" wire:ignore.self x-ref="testAccount"
    x-on:keydown.escape.stop="if ($el.open) { $el.open = false; $refs.accountSummary.focus() }">
    <summary x-ref="accountSummary">
        <span>{{ __('qa-workflow.test_account') }}</span>
        @if ($websiteTestAccount)
            <span class="field-hint" x-show="accountMode !== 'temporary'">{{ __('qa-workflow.account_saved') }}</span>
        @endif
        <x-icon name="expand-more" class="dropdown-indicator" />
    </summary>
    <div class="form-stack disclosure-body">
        <span hidden x-ref="accountData" data-account="{{ json_encode($websiteTestAccount, JSON_THROW_ON_ERROR) }}"></span>
        @if ($websiteTestAccount)
            <div class="account-mode-options">
                <label for="qa-account-mode">{{ __('qa-workflow.account_for_run') }}</label>
                <select id="qa-account-mode" x-bind:value="accountMode === 'edit' ? 'saved' : accountMode" x-on:change="setAccountMode($event.target.value)">
                    <option value="saved">{{ __('qa-workflow.use_saved_account') }}</option>
                    <option value="temporary">{{ __('qa-workflow.use_temporary_account') }}</option>
                </select>
            </div>
            <div class="account-saved-summary" x-show="accountMode === 'saved'" x-cloak>
                <dl>
                    @if ($websiteTestAccount['username'] !== '')
                        <div><dt>{{ __('qa-workflow.test_username') }}</dt><dd>{{ $websiteTestAccount['username'] }}</dd></div>
                    @endif
                    @if ($websiteTestAccount['email'] !== '')
                        <div><dt>{{ __('qa-workflow.test_email') }}</dt><dd>{{ $websiteTestAccount['email'] }}</dd></div>
                    @endif
                    @if ($websiteTestAccount['passwordSaved'])
                        <div><dt>{{ __('qa-workflow.test_password') }}</dt><dd>{{ __('qa-workflow.account_saved') }}</dd></div>
                    @endif
                    @foreach ($websiteTestAccount['fields'] as $field)
                        <div><dt>{{ $field['label'] }}</dt><dd>{{ $field['saved'] ? __('qa-workflow.account_saved') : $field['value'] }}</dd></div>
                    @endforeach
                </dl>
                <div class="action-row">
                    <button type="button" class="button button-secondary" x-on:click="setAccountMode('edit')">{{ __('qa-workflow.edit_test_account') }}</button>
                    <button type="button" class="button button-quiet" x-on:click="removeAccount(@js(__('qa-workflow.confirm_remove_account')))">{{ __('qa-workflow.remove_test_account') }}</button>
                </div>
            </div>
        @endif

        <div class="form-stack" x-show="accountMode !== 'saved'" x-cloak>
            <div class="qa-account-columns">
                <div class="field">
                    <label for="qa-test-username">{{ __('qa-workflow.test_username') }}</label>
                    <input id="qa-test-username" x-ref="testUsername" x-model="accountUsername" type="text" maxlength="254" autocomplete="username" @error('testUsername') aria-invalid="true" @enderror>
                </div>
                <div class="field">
                    <label for="qa-test-email">{{ __('qa-workflow.test_email') }}</label>
                    <input id="qa-test-email" x-ref="testEmail" x-model="accountEmail" type="email" maxlength="254" autocomplete="off" @error('testEmail') aria-invalid="true" @enderror>
                </div>
                <div class="field">
                    <label for="qa-test-password">{{ __('qa-workflow.test_password') }}</label>
                    <div class="action-row account-secret-row" x-show="hasSavedPassword && !replacePassword && !removePassword">
                        <span>{{ __('qa-workflow.account_saved') }}</span>
                        <button class="text-link" type="button" x-on:click="replacePassword = true; $nextTick(() => $refs.testPassword.focus())">{{ __('qa-workflow.replace_secret') }}</button>
                        <button class="text-link" type="button" x-on:click="removePassword = true">{{ __('qa-workflow.remove_secret') }}</button>
                    </div>
                    <input id="qa-test-password" x-ref="testPassword" x-model="accountPassword" x-show="!hasSavedPassword || replacePassword || removePassword"
                        type="password" autocomplete="new-password" maxlength="512" @error('testPassword') aria-invalid="true" @enderror>
                </div>
            </div>
            <p class="field-hint">{{ __('qa-workflow.test_identifier_help') }}</p>

            <template x-for="field in fields" :key="field.id">
                <div class="qa-test-field-row">
                    <div class="field">
                        <label :for="'qa-test-field-label-' + field.id">{{ __('qa-workflow.test_field_label') }}</label>
                        <input :id="'qa-test-field-label-' + field.id" x-model="field.label" maxlength="160" autocomplete="off">
                    </div>
                    <div class="field">
                        <label :for="'qa-test-field-type-' + field.id">{{ __('qa-workflow.test_field_type') }}</label>
                        <select :id="'qa-test-field-type-' + field.id" x-model="field.type" x-bind:disabled="forcedSecret(field.label)"
                            x-effect="if (forcedSecret(field.label)) field.type = 'secret'">
                            <option value="text">{{ __('qa-workflow.field_text') }}</option>
                            <option value="secret">{{ __('qa-workflow.field_secret') }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label :for="'qa-test-field-value-' + field.id">{{ __('qa-workflow.test_field_value') }}</label>
                        <div class="action-row account-secret-row" x-show="field.type === 'secret' && field.saved && !field.replacing">
                            <span>{{ __('qa-workflow.account_saved') }}</span>
                            <button class="text-link" type="button" x-on:click="field.replacing = true; $nextTick(() => document.getElementById('qa-test-field-value-' + field.id)?.focus())">{{ __('qa-workflow.replace_secret') }}</button>
                        </div>
                        <input :id="'qa-test-field-value-' + field.id" x-model="field.value" x-show="field.type !== 'secret' || !field.saved || field.replacing"
                            :type="field.type === 'secret' ? 'password' : 'text'" :autocomplete="field.type === 'secret' ? 'new-password' : 'off'" maxlength="512">
                    </div>
                    <button type="button" class="button button-quiet icon-action"
                        aria-label="{{ __('qa-workflow.remove_test_field') }}" title="{{ __('qa-workflow.remove_test_field') }}"
                        x-on:click="const target = $refs.addTestField; fields = fields.filter(entry => entry.id !== field.id); $nextTick(() => target?.focus())"><x-icon name="close" /></button>
                </div>
            </template>
            <div class="action-row">
                <button type="button" class="button button-quiet" x-ref="addTestField" x-bind:disabled="fields.length >= {{ \App\Services\GuidedRunInput::MAX_EXTRA_FIELDS }}"
                    x-on:click="addField"><x-icon name="add" />{{ __('qa-workflow.add_test_field') }}</button>
                <button type="button" class="button button-secondary" x-on:click="saveAccount" x-bind:disabled="savingAccount">{{ __('qa-workflow.save_test_account') }}</button>
                <button type="button" class="button button-quiet" x-show="accountMode === 'edit'" x-on:click="setAccountMode('saved')">{{ __('ui.cancel') }}</button>
            </div>
        </div>

        @foreach (['testUsername', 'testEmail', 'testPassword', 'testFields', 'testFields.*', 'allowTestWrites'] as $field)
            @foreach (\Illuminate\Support\Arr::flatten($errors->get($field)) as $error)
                <p class="field-error" role="alert" x-init="$refs.testAccount.open = true; $el.closest('.run-options').open = true">{{ $error }}</p>
            @endforeach
        @endforeach
        <label class="policy-option test-write-option">
            <input type="checkbox" wire:model="allowTestWrites" data-run-preference>
            <span>{{ __('qa-workflow.test_writes') }}</span>
        </label>
        <p class="field-hint" role="status" x-cloak x-show="accountSaved" x-transition.opacity>{{ __('qa-workflow.test_account_saved') }}</p>
    </div>
</details>
