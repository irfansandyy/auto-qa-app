<div class="page-heading">
    <div>
        <h1>{{ __('dashboard-panels.nav.rules') }}</h1>
        <p>{{ __('dashboard-panels.rules.description') }}</p>
    </div>
</div>

@if ($project)
    <form class="card preferences-card rule-focus-card" wire:submit="saveRuleSelection" aria-labelledby="rule-focus-title">
        <fieldset class="run-focus" aria-describedby="run-focus-help @error('runSectors') run-focus-error @enderror">
            <legend id="rule-focus-title">{{ __('dashboard-panels.runs.focus') }}</legend>
            <p id="run-focus-help" class="field-hint">{{ __('qa-workflow.focus_help', ['project' => $project->name]) }}</p>
            <div class="run-focus-groups">
                @foreach ($runFocusGroups as $group => $sectors)
                    @if ($sectors !== [])
                        <div role="group" aria-labelledby="run-focus-{{ $group }}">
                            <p class="run-focus-group-label" id="run-focus-{{ $group }}">{{ __('dashboard-panels.runs.groups.'.$group) }}</p>
                            <div class="run-focus-options">
                                @foreach ($sectors as $sector)
                                    <label class="run-focus-option" wire:key="run-focus-sector-{{ $sector }}">
                                        <input type="checkbox" wire:model.live="runSectors" value="{{ $sector }}">
                                        <span>{{ __('qa-rule-catalog.'.$sector) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
            @error('runSectors') <p id="run-focus-error" class="field-error" role="alert">{{ $message }}</p> @enderror
            @error('runSectors.*') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        </fieldset>
        <div class="form-actions">
            <button class="button button-primary" type="submit" wire:loading.attr="disabled" wire:target="saveRuleSelection">{{ __('qa-workflow.save_focus') }}</button>
        </div>
    </form>
@endif

<section class="card qa-rulebook" aria-label="{{ __('dashboard-panels.nav.rules') }}">
    <div class="qa-rule-filters">
        <label class="field" for="qa-rule-search">
            <span>{{ __('dashboard-panels.rules.search') }}</span>
            <input id="qa-rule-search" type="search" wire:model.live.debounce.300ms="ruleSearch" maxlength="100" placeholder="{{ __('dashboard-panels.rules.search_example') }}">
        </label>
        <label class="field" for="qa-rule-sector">
            <span>{{ __('qa-sectors.filter_sector') }}</span>
            <select id="qa-rule-sector" wire:model.live="ruleSector">
                <option value="all">{{ __('qa-sectors.all_sectors') }}</option>
                @foreach ($ruleCategories as $sector => $category)
                    <option value="{{ $sector }}">{{ $category['label'] }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <p class="qa-rule-result-count field-hint" role="status">
        {{ __('dashboard-panels.rules.count', ['matches' => number_format($ruleTotal), 'total' => number_format($ruleCatalogTotal)]) }}
    </p>

    <ul class="qa-rule-list">
        @forelse ($ruleEntries as $rule)
            <li wire:key="qa-rule-{{ $rule['id'] }}">
                <details class="qa-rule-details">
                    <summary class="qa-rule-summary">
                        <span class="qa-rule-name">
                            <code>{{ $rule['id'] }}</code>
                            <strong lang="en">{{ $rule['title'] }}</strong>
                        </span>
                        <span class="qa-rule-metadata">
                            <span>{{ $ruleCategories[$rule['sector']]['label'] ?? $rule['sector'] }}</span>
                            <span class="badge {{ $rule['severity'] === 'high' ? 'badge-warning' : 'badge-neutral' }}">{{ __('ui.severity.'.$rule['severity']) }}</span>
                            <x-icon name="add" class="qa-rule-expand" />
                        </span>
                    </summary>
                    <div class="qa-rule-content">
                        <div>
                            <span class="badge badge-neutral">{{ __('dashboard-panels.rules.mode.'.$rule['mode']) }}</span>
                            <span class="field-hint qa-rule-scope">{{ __('dashboard-panels.rules.scope.'.$rule['scope']) }}</span>
                        </div>
                        <dl>
                            <div>
                                <dt>{{ __('dashboard-panels.rules.check') }}</dt>
                                <dd lang="en">{{ $rule['check'] }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('dashboard-panels.rules.remediation') }}</dt>
                                <dd lang="en">{{ $rule['remediation'] }}</dd>
                            </div>
                        </dl>
                        @if ($project)
                            <button class="button button-secondary" type="button" wire:click="useRuleForGuidance(@js($rule['id']))" wire:loading.attr="disabled" wire:target="useRuleForGuidance">
                                {{ __('dashboard-panels.rules.add_to_guidance') }}
                            </button>
                        @endif
                    </div>
                </details>
            </li>
        @empty
            <li class="qa-rule-empty">{{ __('dashboard-panels.rules.empty') }}</li>
        @endforelse
    </ul>

    @if ($ruleTotalPages > 1)
        <nav class="qa-rule-pagination" aria-label="{{ __('dashboard-panels.rules.pages') }}">
            <button class="button button-secondary" type="button" wire:click="changeRulePage({{ $ruleCurrentPage - 1 }})" wire:loading.attr="disabled" wire:target="changeRulePage" @disabled($ruleCurrentPage <= 1)>
                {{ __('dashboard-panels.rules.previous') }}
            </button>
            <span class="field-hint">{{ __('dashboard-panels.rules.page', ['page' => $ruleCurrentPage, 'total' => $ruleTotalPages]) }}</span>
            <button class="button button-secondary" type="button" wire:click="changeRulePage({{ $ruleCurrentPage + 1 }})" wire:loading.attr="disabled" wire:target="changeRulePage" @disabled($ruleCurrentPage >= $ruleTotalPages)>
                {{ __('dashboard-panels.rules.next') }}
            </button>
        </nav>
    @endif
</section>
