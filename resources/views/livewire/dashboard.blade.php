<div class="workspace" x-data="traceWorkspace" x-on:qa-run-queued.window="useRunUrl($event.detail.url)">
    @if ($pollRuns)
        <span wire:key="active-run-poller" wire:poll.3s="refreshRunStatus" hidden></span>
    @endif

    <aside class="sidebar" aria-label="{{ __('ui.workspace_navigation') }}">
        <a href="{{ route('dashboard') }}" class="brand" aria-label="TRACE"><span class="brand-logo" aria-hidden="true"></span></a>

        @php
            $creatingProject = $panel === 'projects' && $showingProjectForm && ! $editingProjectId;
            $account = auth()->user();
        @endphp

        <details class="project-switcher" wire:ignore.self x-data
            x-on:click.outside="$el.open = false"
            x-on:focusout="if ($event.relatedTarget && !$el.contains($event.relatedTarget)) $el.open = false"
            x-on:keydown.escape="if ($el.open) { $event.stopPropagation(); $el.open = false; $refs.projectsTrigger.focus() }">
            <summary x-ref="projectsTrigger" aria-controls="projects-menu">
                <x-icon :name="$project && ! $creatingProject ? 'folder' : 'add'" />
                <span class="project-switcher-label">
                    <strong>{{ $project && ! $creatingProject ? $project->name : __('ui.new_project') }}</strong>
                </span>
                <x-icon name="expand-more" class="dropdown-indicator" />
            </summary>
            <div class="sidebar-menu-panel project-switcher-menu" id="projects-menu">
                @if ($projects->isNotEmpty())
                    <div class="project-switcher-list">
                        @foreach ($projects as $item)
                            <a class="sidebar-menu-item" href="{{ route('projects.workspace', [$item, in_array($panel, ['rules', ...$repositorySections], true) ? $panel : 'runs']) }}"
                                @if ($selectedProjectId === $item->id && ! $creatingProject) aria-current="true" @endif>
                                <x-icon name="folder" />
                                <span>{{ $item->name }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
                <div class="project-switcher-actions">
                    <button class="sidebar-menu-item" type="button" wire:click="newProject" x-on:click="$el.closest('details').open = false; $refs.projectsTrigger.focus()">
                        <x-icon name="add" />
                        {{ __('ui.new_project') }}
                    </button>
                    @if ($projects->isNotEmpty())
                        <button class="sidebar-menu-item" type="button" wire:click="manageProjects" x-on:click="$el.closest('details').open = false; $refs.projectsTrigger.focus()" @if ($panel === 'projects' && ! $showingProjectForm) aria-current="page" @endif>
                            <x-icon name="settings" />
                            {{ __('ui.manage_projects') }}
                        </button>
                    @endif
                </div>
            </div>
        </details>

        <nav class="main-nav" aria-label="{{ __('ui.main_navigation') }}">
            @foreach (['workspace' => 'dashboard', 'changes' => 'code', 'rules' => 'assignment', 'files' => 'description', 'git' => 'commit', 'pull-requests' => 'merge'] as $destination => $icon)
                <a wire:key="workspace-nav-{{ $destination }}"
                    href="{{ $project ? route('projects.workspace', [$project, $destination === 'workspace' ? 'runs' : $destination]) : route('dashboard', ['panel' => $destination]) }}"
                    class="nav-item {{ $panel === $destination ? 'is-active' : '' }}" @if ($panel === $destination) aria-current="page" @endif>
                    <x-icon :name="$icon" />
                    {{ $destination === 'rules' ? __('dashboard-panels.nav.rules') : __('workspace.nav.'.$destination) }}
                </a>
            @endforeach
        </nav>

        <div class="sidebar-account" x-data>
            <div class="account-avatar" aria-hidden="true">
                <span>{{ $account->initials() }}</span>
                @if ($account->profile_photo_path)
                    <img src="{{ route('settings.profile-photo.show') }}" alt="" width="36" height="36"
                        x-init="if ($el.complete && !$el.naturalWidth) $el.hidden = true" x-on:error="$el.hidden = true">
                @endif
            </div>
            <div class="account-identity">
                <strong title="{{ $account->name }}">{{ $account->name }}</strong>
                <span title="{{ $account->email }}">{{ $account->email }}</span>
            </div>
            <details class="account-menu" wire:ignore.self
                x-on:click.outside="$el.open = false"
                x-on:focusout="if ($event.relatedTarget && !$el.contains($event.relatedTarget)) $el.open = false"
                x-on:keydown.escape="if ($el.open) { $event.stopPropagation(); $el.open = false; $refs.accountTrigger.focus() }">
                <summary x-ref="accountTrigger" aria-label="{{ __('ui.account_menu') }}" title="{{ __('ui.account_menu') }}" aria-controls="account-menu-panel">
                    <x-icon name="more-vert" />
                    <x-icon name="expand-more" class="dropdown-indicator" />
                </summary>
                <div class="sidebar-menu-panel account-menu-panel" id="account-menu-panel">
                    <button class="sidebar-menu-item" type="button" wire:click="setPanel('settings')" x-on:click="$el.closest('details').open = false; $refs.accountTrigger.focus()" @if ($panel === 'settings') aria-current="page" @endif>
                        <x-icon name="settings" />
                        {{ __('ui.settings') }}
                    </button>
                    <a class="sidebar-menu-item" href="{{ route('docs.github-app') }}">
                        <x-icon name="assignment" />
                        {{ __('ui.help') }}
                    </a>
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button class="sidebar-menu-item" type="submit">
                            <x-icon name="logout" />
                            {{ __('ui.sign_out') }}
                        </button>
                    </form>
                </div>
            </details>
        </div>
    </aside>

    <main id="main" class="main-content" tabindex="-1" wire:key="panel-{{ $selectedProjectId }}-{{ $panel }}">
        <div class="page-body">
            @if ($notice)
                <div class="notice notice-success" role="status">{{ $notice }}</div>
            @endif

            @if ($panel === 'settings')
                <div class="page-heading">
                    <div>
                        <h1>{{ __('ui.settings') }}</h1>
                    </div>
                </div>

                @if (session('preferences_saved'))
                    <div class="notice notice-success" role="status">{{ __('preferences.saved') }}</div>
                @endif

                @include('partials.profile-photo-settings')

                <section class="card preferences-card" aria-labelledby="preferences-heading">
                    <div class="section-heading">
                        <div>
                            <h2 id="preferences-heading">{{ __('preferences.heading') }}</h2>
                        </div>
                    </div>

                    @if ($errors->has('locale') || $errors->has('theme') || $errors->has('accent'))
                        <div class="notice notice-error" role="alert">
                            @error('locale')<p>{{ $message }}</p>@enderror
                            @error('theme')<p>{{ $message }}</p>@enderror
                            @error('accent')<p>{{ $message }}</p>@enderror
                        </div>
                    @endif

                    <form method="POST" action="{{ route('settings.preferences') }}" x-data @change="$el.requestSubmit()">
                        @csrf
                        <div class="preference-row">
                            <div>
                                <h3 id="language-label">{{ __('preferences.language') }}</h3>
                            </div>
                            <div class="segmented-control" role="radiogroup" aria-labelledby="language-label">
                                <label>
                                    <input type="radio" name="locale" value="en" @checked(old('locale', app()->getLocale()) === 'en')>
                                    <span lang="en">English</span>
                                </label>
                                <label>
                                    <input type="radio" name="locale" value="id" @checked(old('locale', app()->getLocale()) === 'id')>
                                    <span lang="id">Bahasa Indonesia</span>
                                </label>
                            </div>
                        </div>

                        <div class="preference-row">
                            <div>
                                <h3 id="appearance-label">{{ __('preferences.appearance') }}</h3>
                            </div>
                            <div class="segmented-control" role="radiogroup" aria-labelledby="appearance-label">
                                <label>
                                    <input type="radio" name="theme" value="light" @checked(old('theme', $theme ?? 'dark') === 'light')>
                                    <span>{{ __('preferences.light') }}</span>
                                </label>
                                <label>
                                    <input type="radio" name="theme" value="dark" @checked(old('theme', $theme ?? 'dark') === 'dark')>
                                    <span>{{ __('preferences.dark') }}</span>
                                </label>
                            </div>
                        </div>

                        <div class="preference-row">
                            <div>
                                <h3 id="accent-label">{{ __('preferences.accent') }}</h3>
                            </div>
                            <div class="accent-picker" role="radiogroup" aria-labelledby="accent-label">
                                @foreach (\App\Models\User::ACCENTS as $option)
                                    <label class="accent-option" data-accent-option="{{ $option }}">
                                        <input type="radio" name="accent" value="{{ $option }}" @checked(old('accent', $accent ?? \App\Models\User::DEFAULT_ACCENT) === $option)>
                                        <span><i class="accent-swatch" aria-hidden="true"></i>{{ __('preferences.accents.'.$option) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <noscript><button type="submit" class="button button-primary">{{ __('preferences.save') }}</button></noscript>
                    </form>
                </section>

                @include('partials.github-settings')
                @include('partials.model-settings')

                <section class="card preferences-card" aria-labelledby="connections-heading">
                    <div class="section-heading">
                        <h2 id="connections-heading">{{ __('ui.connections') }}</h2>
                    </div>

                    <div class="preference-row">
                        <div>
                            <h3>{{ __('ui.browser_worker') }}</h3>
                            <p>{{ __('ui.browser_worker_description') }}</p>
                            <p class="fine-print">{{ __('ui.browser_worker_hint') }}</p>
                        </div>
                        <span class="badge {{ $browserReady ? 'badge-success' : 'badge-warning' }}">{{ $browserReady ? __('ui.worker_configured') : __('ui.setup_needed') }}</span>
                    </div>

                    <div class="preference-row">
                        <div>
                            <h3>{{ __('ui.agent_model') }}</h3>
                            <p>{{ __('ui.agent_model_description') }}</p>
                            <p class="fine-print">{{ __('ui.model_settings_hint') }}</p>
                        </div>
                        <span class="badge {{ $modelReady ? 'badge-success' : 'badge-warning' }}">{{ $modelReady ? __('ui.address_configured') : __('ui.setup_needed') }}</span>
                    </div>
                </section>

                <details class="run-help settings-help" wire:ignore.self>
                    <summary>
                        <span>{{ __('ui.setup_github_access') }}</span>
                        <x-icon name="expand-more" class="dropdown-indicator" />
                    </summary>
                    <div class="disclosure-body setup-guide">
                        <div class="section-heading">
                            <a class="text-link" href="https://github.com/settings/apps/new" target="_blank" rel="noopener noreferrer">{{ __('ui.create_github_app') }}</a>
                        </div>
                        <ol class="setup-steps">
                            <li>
                                <div>
                                    <strong>{{ __('ui.create_app_heading') }}</strong>
                                    <p>{{ __('ui.create_app_description') }}</p>
                                </div>
                            </li>
                            <li>
                                <div>
                                    <strong>{{ __('ui.repository_permissions_heading') }}</strong>
                                    <p>{{ __('ui.repository_permissions_description') }}</p>
                                </div>
                            </li>
                            <li>
                                <div>
                                    <strong>{{ __('ui.configure_server_heading') }}</strong>
                                    <p>{{ __('dashboard-panels.github.configure_server') }}</p>
                                    <a class="inline-link" href="{{ route('docs.github-app') }}#permissions">{{ __('ui.github_app_guide') }}</a>
                                </div>
                            </li>
                            <li>
                                <div>
                                    <strong>{{ __('ui.install_access_heading') }}</strong>
                                    <p>{{ __('dashboard-panels.github.install_and_check') }}</p>
                                </div>
                            </li>
                        </ol>
                        <p class="guide-callout">
                            {{ __('ui.policy_authorization_before') }} <strong>{{ __('ui.verified_draft_pr') }}</strong> {{ __('ui.policy_authorization_after') }}
                        </p>
                    </div>
                </details>
            @elseif (in_array($panel, $repositorySections, true))
                <livewire:repository-workspace
                    :defer="filled($project?->repository_url)"
                    :section="$panel"
                    :project-id="$project?->id"
                    :run-id="$repositoryRunId"
                    :pull-number="$repositoryPullNumber"
                    :candidate-id="$repositoryCandidateId"
                    :change-path="is_string(request()->query('file')) ? request()->query('file') : null"
                    :key="'repository-'.$panel.'-'.$selectedProjectId.'-'.$repositoryRunId.'-'.$repositoryPullNumber"
                />
            @elseif ($panel === 'projects')
                @include('partials.project-management')
            @elseif ($panel === 'rules')
                @include('partials.qa-rulebook')
            @else
                <div class="page-heading">
                    <div>
                        <h1>{{ __('workspace.nav.workspace') }}</h1>
                        @if ($project)<p class="workspace-project-name">{{ $project->name }}</p>@endif
                    </div>
                    @if ($project)
                        <div class="action-row run-primary-actions">
                            <a class="button button-quiet icon-action" href="{{ route('projects.workspace', [$project, 'runs', 'setup' => 'repository']) }}"
                                title="{{ __('dashboard-panels.project.settings') }}" aria-label="{{ __('dashboard-panels.project.settings') }}"><x-icon name="settings" /></a>
                            <button class="button button-primary" type="submit" form="qa-run-setup" wire:loading.attr="disabled" wire:target="startRun" @disabled(! $canStartRun)>
                                <x-icon name="play" />
                                <span wire:loading.remove wire:target="startRun">{{ __($runMode === 'check_and_fix' ? 'qa-workflow.start_fix' : 'qa-workflow.start_checks') }}</span>
                                <span wire:loading wire:target="startRun">{{ __('ui.queueing') }}</span>
                            </button>
                        </div>
                    @endif
                </div>

                @if ($project)
                    @error('run')
                        <div id="run" class="notice notice-error" role="alert">{{ $message }}</div>
                    @enderror
                    @if (! $canStartRun)
                        <div class="notice notice-warning">
                            {{ $runConfigurationIssue }}
                            @if ($runConfigurationIssue === __('ui.configure_browser_hint'))
                                <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#model-settings-heading">{{ __('ui.open_settings') }}</a>
                            @elseif (in_array($runConfigurationIssue, [__('qa-workflow.focus_requires_repository'), __('qa-workflow.repair_requires_project')], true))
                                <button class="inline-link" type="button" wire:click="editProject({{ $project->id }})">{{ __('dashboard-panels.project.settings') }}</button>
                            @elseif ($runConfigurationIssue === __('qa-workflow.repair_reasons.model_unavailable'))
                                <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#model-settings-heading">{{ __('ui.open_settings') }}</a>
                            @elseif ($runConfigurationIssue === __('repository-access.denied'))
                                <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#github-connection">{{ __('dashboard-panels.github.account_settings') }}</a>
                            @elseif ($runConfigurationIssue === __('qa-workflow.repair_requires_focus'))
                                <button class="inline-link" type="button" wire:click="setPanel('rules')">{{ __('qa-workflow.edit_focus') }}</button>
                            @endif
                            @if ($runMode === \App\Models\QaRun::CHECK_AND_FIX && in_array($runConfigurationIssue, [
                                __('qa-workflow.repair_reasons.model_unavailable'),
                                __('repository-access.denied'),
                                __('qa-workflow.repair_requires_focus'),
                                __('qa-workflow.repair_requires_project'),
                            ], true))
                                <button class="inline-link" type="button" wire:click="switchToChecksOnly">{{ __('ui.switch_to_checks_only') }}</button>
                            @endif
                        </div>
                    @elseif (filled($runGuidance) && ! $modelReady)
                        <div class="notice notice-warning">
                            {{ __('qa-workflow.guided_model_required') }}
                            <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#model-settings-heading">{{ __('ui.open_settings') }}</a>
                        </div>
                    @endif
                    <section class="card project-overview">
                        <div class="project-overview-heading">
                            <div class="project-summary">
                                <div class="project-links">
                                    @if ($project->repository_url)
                                    <a href="{{ $project->repository_url }}" target="_blank" rel="noopener noreferrer">
                                        <x-icon name="github" />
                                        {{ preg_replace('~^https://github.com/~', '', $project->repository_url) }}
                                    </a>
                                    @endif
                                    <a href="{{ $project->website_url }}" target="_blank" rel="noopener noreferrer">
                                        <x-icon name="browser" />
                                        {{ $project->website_url }}
                                    </a>
                                </div>
                            </div>
                            <div class="project-connection-bar">
                                <span class="project-target">{{ $project->target_mode === 'local' ? __('ui.local_target') : __('ui.public_target') }}</span>
                                <span class="badge badge-{{ $repositoryReadiness['tone'] }}" data-connection-state="{{ $repositoryReadiness['state'] }}">
                                    {{ $repositoryReadiness['label'] }}
                                </span>
                                <button class="button button-secondary button-compact" type="button" wire:click="checkConnection" wire:loading.attr="disabled" wire:target="checkConnection">
                                    <x-icon name="refresh" />
                                    <span wire:loading.remove wire:target="checkConnection">{{ __('ui.check_connection') }}</span>
                                    <span wire:loading wire:target="checkConnection">{{ __('ui.checking_access') }}</span>
                                </button>
                            </div>
                        </div>
                        <details class="run-options" wire:ignore.self @if (! $run) open @endif
                            x-on:keydown.escape.stop="if ($el.open) { $el.open = false; $el.querySelector(':scope > summary')?.focus() }">
                            <summary>
                                <span>{{ __('qa-workflow.setup_heading') }}</span>
                                <span class="field-hint">{{ __('qa-workflow.'.$runMode) }} · {{ __('qa-workflow.review_depths.'.$reviewDepth) }}</span>
                                <x-icon name="expand-more" class="dropdown-indicator" />
                            </summary>
                            @include('partials.run-setup')
                        </details>
                        <details class="run-help" wire:ignore.self
                            x-on:keydown.escape.stop="if ($el.open) { $el.open = false; $el.querySelector(':scope > summary')?.focus() }">
                            <summary>
                                <span>{{ __('qa-workflow.run_help') }}</span>
                                <x-icon name="expand-more" class="dropdown-indicator" />
                            </summary>
                            <div class="disclosure-body">
                                <p>{{ __('qa-workflow.checks_only_help') }} {{ __('qa-workflow.check_and_fix_help') }}</p>
                                <p>{{ __('qa-workflow.review_depth_help.'.$reviewDepth) }}</p>
                                <p>{{ __('dashboard-panels.runs.guidance_help') }}</p>
                                <p>{{ __('qa-workflow.test_account_help') }} {{ __('qa-workflow.test_writes_help') }}</p>
                                @if ($project->repository_url && ! $project->deployed_sha)
                                    <p>{{ __('dashboard-panels.runs.sha_fallback') }}</p>
                                @endif
                                @if ($canFixProject && $runMode === 'check_and_fix')
                                    <p>{{ __($project->repair_policy === 'suggest_only' ? 'ui.suggest_only_description' : 'qa-workflow.publication_help.'.$publicationMode) }}</p>
                                @endif
                            </div>
                        </details>
                    </section>

                    @include('partials.connection-status-notice', ['connection' => $connection, 'repositoryUrl' => $project->repository_url])
                    <div class="run-layout {{ $runs->isEmpty() ? 'is-empty' : '' }}">
                        @if ($runs->isNotEmpty())
                            <aside class="run-aside">
                                <div class="mobile-run-picker">
                                    <label for="mobile-run-history">{{ __('ui.recent_runs') }}</label>
                                    <select id="mobile-run-history" x-on:change="window.location.assign($event.target.value)">
                                        @foreach ($runs as $previous)
                                            <option value="{{ route('projects.workspace', [$project, 'runs', $previous->publicReference(), 'history' => $historyPage > 1 ? $historyPage : null]) }}" @selected($selectedRunId === $previous->id)>
                                                {{ __('ui.run_number', ['number' => $previous->number]) }} · {{ __('ui.status.'.$previous->status) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <section class="card history-card">
                                    <div class="section-heading">
                                        <h2>{{ __('ui.recent_runs') }}</h2>
                                    </div>
                                    @foreach ($runs as $previous)
                                        <a class="history-item {{ $selectedRunId === $previous->id ? 'is-selected' : '' }}" href="{{ route('projects.workspace', [$project, 'runs', $previous->publicReference(), 'history' => $historyPage > 1 ? $historyPage : null]) }}" wire:key="history-{{ $previous->id }}" @if ($selectedRunId === $previous->id) aria-current="page" @endif>
                                            <span>
                                                <strong>{{ __('ui.run_number', ['number' => $previous->number]) }}</strong>
                                                <x-local-time :date="$previous->created_at" :identity="'history-'.$previous->id" />
                                                @if ($previous->advanced)
                                                    <span>{{ __($previous->guidance ? 'ui.guided_run' : 'ui.automatic_run') }}</span>
                                                @endif
                                            </span>
                                            <span class="history-status">
                                                <span class="history-indicator history-indicator-{{ in_array($previous->status, ['failed', 'blocked', 'needs_configuration', 'verification_failed'], true) ? 'attention' : (in_array($previous->status, $terminalStatuses, true) ? 'finished' : 'active') }}" aria-hidden="true"></span>
                                                {{ __('ui.status.'.$previous->status) }}
                                            </span>
                                        </a>
                                    @endforeach
                                    @if ($historyPage > 1 || $hasMoreRuns)
                                        <nav class="run-history-pagination" aria-label="{{ __('qa-workflow.history_pages') }}">
                                            <button class="button button-secondary" type="button" wire:click="changeHistoryPage({{ $historyPage - 1 }})" @disabled($historyPage <= 1)>{{ __('dashboard-panels.rules.previous') }}</button>
                                            <button class="button button-secondary" type="button" wire:click="changeHistoryPage({{ $historyPage + 1 }})" @disabled(! $hasMoreRuns)>{{ __('dashboard-panels.rules.next') }}</button>
                                        </nav>
                                    @endif
                                </section>
                            </aside>
                        @endif
                        <section class="card run-main">
                            @if (! $run)
                                <div class="empty-run">
                                    <h2>{{ __('ui.no_runs') }}</h2>
                                    <p>{{ __('ui.start_project_hint') }}</p>
                                </div>
                            @else
                                @php
                                    $steps = $run->steps->sortBy('sequence');
                                    $runFinished = in_array($run->status, $terminalStatuses, true);
                                    $previewFor = function ($step): ?string {
                                        $name = $step->data['preview_artifact'] ?? null;

                                        return is_string($name) && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $name) ? $name : null;
                                    };
                                    $latestBrowserStep = $steps->last(fn ($step) => $previewFor($step) !== null);
                                    $activityMessages = $run->automatic ? __('ui.automatic_activity') : [];
                                    $activityMessage = fn ($key, string $fallback, array $replacements = []): string =>
                                        is_string($key) && isset($activityMessages[$key])
                                            ? __('ui.automatic_activity.'.$key, $replacements)
                                            : $fallback;
                                    $browserStage = match ($run->status) {
                                        'queued' => 'queued',
                                        'testing' => ($steps->last()?->data['message'] ?? null) === 'repository_scan' ? 'reviewing_source' : ($latestBrowserStep ? 'testing' : 'opening'),
                                        'diagnosing' => 'diagnosing',
                                        'repairing' => 'repairing',
                                        'publication_queued', 'publishing' => 'publishing',
                                        default => 'finished',
                                    };
                                @endphp
                                <div class="run-detail-body" wire:key="run-detail-{{ $run->id }}" x-data="traceRunSections({{ $run->id }})" x-on:toggle.capture="syncDetails()" x-on:click="handleAnchorClick($event)">
                                <div class="section-heading">
                                    <div class="run-heading">
                                        <h2>{{ __('ui.run_number', ['number' => $run->number]) }}</h2>
                                        <div class="run-copy-wrap" x-data="traceClipboard(@js(route('projects.workspace', [$project, 'runs', $run->publicReference()])))">
                                            <button class="button button-quiet icon-action" type="button" x-on:click="copy" title="{{ __('qa-workflow.copy_run_link') }}" aria-label="{{ __('qa-workflow.copy_run_link') }}">
                                                <x-icon name="link" />
                                            </button>
                                            <span class="field-hint run-copy-status" role="status" x-show="copied" x-transition.opacity x-cloak>{{ __('qa-workflow.copied') }}</span>
                                        </div>
                                    </div>
                                    <span data-run-state="{{ $run->status }}" class="badge {{ $run->status === 'completed' ? 'badge-success' : (in_array($run->status, ['failed', 'blocked', 'needs_configuration', 'verification_failed']) ? 'badge-warning' : 'badge-neutral') }}">
                                        {{ __('ui.status.'.$run->status) }}
                                    </span>
                                </div>
                                <div class="run-meta">
                                    <x-local-time :date="$run->created_at" :identity="'created-'.$run->id" :label="__('ui.created_at', ['time' => ''])" />
                                    @if ($run->finished_at)
                                        <x-local-time :date="$run->finished_at" :identity="'finished-'.$run->id" :label="__('ui.finished_at', ['time' => ''])" :time-only="true" />
                                    @endif
                                    @if ($run->advanced)
                                        <span>{{ __($run->guidance ? 'ui.guided_run' : 'ui.automatic_run') }}</span>
                                    @endif
                                    @if (in_array($run->run_mode, ['checks_only', 'check_and_fix'], true))
                                        <span>{{ __('qa-workflow.'.$run->run_mode) }}</span>
                                    @endif
                                    @if (! $runFinished && $run->status !== 'publishing')
                                        <button class="text-link danger-link" type="button" wire:click="cancelRun({{ $run->id }})" wire:loading.attr="disabled" wire:target="cancelRun">{{ __('ui.cancel_run') }}</button>
                                    @endif
                                    <button
                                        type="button"
                                        class="button button-secondary button-compact run-sections-toggle-all"
                                        aria-expanded="true"
                                        :aria-expanded="allCollapsed ? 'false' : 'true'"
                                        x-on:click="toggleAllSections()"
                                        x-text="allCollapsed ? @js(__('ui.run_sections.expand_all')) : @js(__('ui.run_sections.collapse_all'))">
                                        {{ __('ui.run_sections.collapse_all') }}
                                    </button>
                                </div>

                                @if (! $runFinished)
                                    @include('partials.run-live-progress')
                                @endif

                                @if ($run->error)
                                    <div class="notice notice-error" role="alert">{{ $run->error }}</div>
                                @endif

                                @if ($runPullNumber)
                                    @php
                                        $publicationState = $run->report['publication_state'] ?? 'draft';
                                        $pullIsClosedOrMerged = in_array($publicationState, ['merged', 'closed'], true);
                                        $pullIsOpen = in_array($publicationState, ['opened', 'auto_merge_enabled'], true);
                                    @endphp
                                    @if (! $pullIsClosedOrMerged)
                                        <div class="pr-result pr-result-top">
                                            <div>
                                                <strong>{{ __($pullIsOpen ? 'run-results.publication.'.$publicationState : 'ui.draft_pr_ready') }}</strong>
                                                <p>{{ __($publicationState === 'auto_merge_enabled' ? 'run-results.publication.auto_merge_hint' : 'ui.review_repair_hint') }}</p>
                                            </div>
                                            <a class="button button-secondary" href="{{ route('dashboard', ['project' => $project->id, 'panel' => 'pull-requests', 'pull' => $runPullNumber]) }}">
                                                <x-icon name="github" /> {{ __($pullIsOpen ? 'run-results.review_pr' : 'ui.review_draft_pr') }}
                                            </a>
                                        </div>
                                    @endif
                                @endif

                                @include('partials.run-source-reference')

                                @include('partials.run-rule-results', ['results' => $run->report['rule_results'] ?? []])
                                @include('partials.run-rule-reference')

                                @include('partials.run-report-summary')
                                @include('partials.run-guided-scenarios')
                                @include('partials.run-repair-summary')

                                @if ($runFinished)
                                    @include('partials.run-agent-activity')
                                @endif

                                @if ($run->advanced && filled($safeGuidance = \App\Services\GuidedRunInput::guidance($run->guidance)))
                                    <x-run-section
                                        key="run-guidance"
                                        :title="__('ui.run_guidance')"
                                        heading-id="run-guidance-heading"
                                        :default-collapsed="true">
                                        <p class="review-guidance">{{ $safeGuidance }}</p>
                                    </x-run-section>
                                @endif

                                @if (is_array($run->report['audit']['sectors'] ?? null))
                                    @include('partials.qa-sector-report', ['audit' => $run->report['audit']])
                                @elseif (is_array($audit = $run->report['audit'] ?? null))
                                    @php
                                        $repositoryAudit = $audit['repository'] ?? [];
                                        $frontendAudit = $audit['frontend'] ?? [];
                                        $auditStatuses = __('ui.audit.status');
                                        $coverageStatus = fn (?string $status): string => $auditStatuses[$status ?? 'not_checked'] ?? $auditStatuses['unavailable'];
                                    @endphp
                                    <x-run-section
                                        key="audit-coverage"
                                        :title="__('ui.audit.title')"
                                        heading-id="audit-coverage-heading"
                                        class="audit-coverage">
                                        <dl class="coverage-list">
                                            <div>
                                                <dt>{{ __('ui.audit.frontend') }}</dt>
                                                <dd>{{ $coverageStatus($frontendAudit['status'] ?? null) }}</dd>
                                                @if (($frontendAudit['pages_reviewed'] ?? 0) > 0)
                                                    <dd class="field-hint">{{ trans_choice('ui.audit.pages', $frontendAudit['pages_reviewed']) }}</dd>
                                                @endif
                                                @if (isset($frontendAudit['viewports']['desktop']['width'], $frontendAudit['viewports']['mobile']['width']))
                                                    <dd class="field-hint">{{ __('ui.audit.viewports', ['desktop' => $frontendAudit['viewports']['desktop']['width'], 'mobile' => $frontendAudit['viewports']['mobile']['width']]) }}</dd>
                                                @endif
                                            </div>
                                            <div>
                                                <dt>{{ __('ui.audit.hardening') }}</dt>
                                                <dd>{{ $coverageStatus($audit['hardening']['status'] ?? null) }}</dd>
                                            </div>
                                            <div>
                                                <dt>{{ __('ui.audit.source') }}</dt>
                                                <dd>{{ $coverageStatus($repositoryAudit['source_status'] ?? null) }}</dd>
                                                @if (isset($repositoryAudit['files_reviewed']))
                                                    <dd class="field-hint">{{ trans_choice('ui.audit.files', $repositoryAudit['files_reviewed']) }}</dd>
                                                @endif
                                                @if (($repositoryAudit['source_matches_deployment'] ?? null) === false)
                                                    <dd class="field-hint">{{ __('ui.audit.unbound') }}</dd>
                                                @endif
                                            </div>
                                            <div>
                                                <dt>{{ __('ui.audit.dependencies') }}</dt>
                                                <dd>{{ $coverageStatus($repositoryAudit['advisory_status'] ?? null) }}</dd>
                                                @if (isset($repositoryAudit['packages_reviewed']))
                                                    <dd class="field-hint">{{ trans_choice('ui.audit.packages', $repositoryAudit['packages_reviewed']) }}</dd>
                                                @endif
                                                @if (($repositoryAudit['packages_skipped'] ?? 0) > 0)
                                                    <dd class="field-hint">{{ trans_choice('ui.audit.packages_skipped', $repositoryAudit['packages_skipped']) }}</dd>
                                                @endif
                                            </div>
                                        </dl>
                                    </x-run-section>
                                @endif

                                @if ($latestBrowserStep || ! $runFinished)
                                    <x-run-section
                                        key="browser-activity"
                                        :title="__('ui.browser_activity')"
                                        heading-id="browser-activity-heading"
                                        class="browser-activity"
                                        wire:key="browser-activity-{{ $run->id }}">
                                        @if ($latestBrowserStep)
                                            <x-slot:actions>
                                                <a class="text-link browser-frame-link" href="{{ route('runs.evidence', [$run, $previewFor($latestBrowserStep)]) }}" target="_blank" rel="noopener noreferrer">
                                                    {{ __('ui.open_latest_screenshot') }}
                                                </a>
                                            </x-slot:actions>
                                        @endif
                                        <p class="browser-stage" role="status" aria-live="polite" aria-atomic="true">{{ __('ui.browser_stage.'.$browserStage, ['number' => $latestBrowserStep?->sequence]) }}</p>
                                        @if (is_array($run->report['guided_scenarios'] ?? null))
                                            <p class="field-hint">{{ __(isset($run->report['guided_trace']) ? 'run-results.scenarios.redacted_evidence' : ($latestBrowserStep ? 'run-results.scenarios.public_screenshots' : 'run-results.scenarios.text_evidence')) }}</p>
                                        @endif
                                        @if ($latestBrowserStep)
                                            <figure class="browser-frame" wire:key="latest-preview-{{ $run->id }}">
                                                <img src="{{ route('runs.evidence', [$run, $previewFor($latestBrowserStep)]) }}" alt="{{ __('ui.step_screenshot_alt', ['number' => $latestBrowserStep->sequence]) }}" decoding="async">
                                                <figcaption>{{ __('ui.latest_screenshot_step', ['number' => $latestBrowserStep->sequence]) }}</figcaption>
                                            </figure>
                                        @else
                                            <div class="browser-frame browser-frame-empty">
                                                <x-icon name="browser" />
                                                <p>{{ __($runFinished ? 'ui.no_browser_screenshots' : 'ui.first_screenshot_pending') }}</p>
                                            </div>
                                        @endif
                                    </x-run-section>
                                @endif

                                <x-run-section
                                    key="timeline"
                                    :title="__('ui.run_sections.timeline')"
                                    heading-id="run-timeline-heading"
                                    :summary="$steps->isNotEmpty() ? trans_choice('ui.run_sections.steps_count', $steps->count(), ['count' => $steps->count()]) : null"
                                    class="run-timeline-section">
                                    <ol class="run-timeline">
                                        @forelse ($steps as $step)
                                            @php
                                                $stepPreview = $previewFor($step);
                                            @endphp
                                            <li wire:key="run-step-{{ $step->id }}">
                                                <span class="step-index" aria-hidden="true">{{ $step->sequence }}</span>
                                                <div>
                                                    <span class="timeline-kind">{{ __('ui.kind.'.$step->kind) }}</span>
                                                    <p>{{ $activityMessage($step->data['message'] ?? null, $step->summary, ['label' => $step->data['label'] ?? '', 'status' => $step->data['document_status'] ?? '']) }}</p>
                                                    @if ($stepPreview)
                                                        <details class="step-screenshot" wire:ignore.self x-data="{ opened: false }" @toggle="if ($el.open) opened = true">
                                                            <summary>
                                                                <x-icon name="image" />
                                                                {{ __('ui.step_screenshot', ['number' => $step->sequence]) }}
                                                            </summary>
                                                            <template x-if="opened">
                                                                <a class="step-screenshot-image" href="{{ route('runs.evidence', [$run, $stepPreview]) }}" target="_blank" rel="noopener noreferrer">
                                                                    <img src="{{ route('runs.evidence', [$run, $stepPreview]) }}" alt="{{ __('ui.step_screenshot_alt', ['number' => $step->sequence]) }}" loading="lazy" decoding="async">
                                                                </a>
                                                            </template>
                                                            <noscript><a class="text-link" href="{{ route('runs.evidence', [$run, $stepPreview]) }}">{{ __('ui.view_screenshot') }}</a></noscript>
                                                        </details>
                                                    @endif
                                                </div>
                                            </li>
                                        @empty
                                            <li class="timeline-empty">
                                                <p>{{ $run->status === 'queued' ? __('ui.queue_wait_hint') : __('ui.no_steps_hint') }}</p>
                                            </li>
                                        @endforelse
                                    </ol>
                                </x-run-section>

                                @if (! is_array($run->report['audit']['sectors'] ?? null) && $run->findings->isNotEmpty())
                                    <x-run-section
                                        key="findings"
                                        :title="__('ui.findings_count', ['count' => $run->findings->count()])"
                                        heading-id="run-findings-heading"
                                        section-id="findings">
                                        @foreach ($run->findings as $finding)
                                            @include('partials.qa-finding', ['finding' => $finding])
                                        @endforeach
                                    </x-run-section>
                                @endif

                                @include('partials.repair-visual-comparison')

                                @if (! empty($run->report['artifacts']) || isset($run->report['guided_trace']))
                                    <x-run-section
                                        key="browser-evidence"
                                        :title="__('ui.browser_evidence')"
                                        heading-id="browser-evidence-heading">
                                        <ul class="artifact-list">
                                            @if (isset($run->report['guided_trace']))
                                                <li><a class="text-link" href="{{ route('runs.guided-trace', $run) }}">{{ __('run-results.scenarios.download_diagnostics') }}</a></li>
                                            @endif
                                            @foreach (($run->report['artifacts'] ?? []) as $artifact)
                                                @if (is_array($artifact) && is_string($artifact['filename'] ?? null) && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.(png|zip)\z/', $artifact['filename']))
                                                    <li>
                                                        <a class="text-link" href="{{ route('runs.evidence', [$run, $artifact['filename']]) }}" @if (str_ends_with($artifact['filename'], '.png')) target="_blank" rel="noopener noreferrer" @endif>
                                                            <x-icon :name="str_ends_with($artifact['filename'], '.png') ? 'image' : 'download'" />
                                                            {{ str_ends_with($artifact['filename'], '.png') ? __('ui.view_screenshot') : __('ui.download_trace') }}
                                                        </a>
                                                        <span class="field-hint">{{ $artifact['filename'] }}</span>
                                                    </li>
                                                @endif
                                            @endforeach
                                        </ul>
                                    </x-run-section>
                                @endif

                                </div>
                            @endif
                        </section>

                    </div>
                @else
                    <section class="card empty-run">
                        <h2>{{ __('ui.no_projects') }}</h2>
                        <p>{{ __('ui.add_project_hint') }}</p>
                        <button class="button button-primary" wire:click="newProject" type="button">
                            <x-icon name="add" />
                            {{ __('ui.add_project') }}
                        </button>
                    </section>
                @endif
            @endif
        </div>
    </main>
</div>
