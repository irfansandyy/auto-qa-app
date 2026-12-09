<section class="repo-workspace" aria-labelledby="repo-workspace-title">
    <header class="repo-workspace-header">
        <div>
            <h1 id="repo-workspace-title">{{ __('repository-workspace.'.$section) }}</h1>
            @if ($project?->repository_url)
                <p class="repo-workspace-name">{{ preg_replace('~^https://github\.com/|(?:\.git|/)$~', '', $project->repository_url) }}</p>
            @endif
        </div>

        @if ($project?->repository_url)
            <div class="repo-workspace-actions">
                @if (in_array($section, ['files', 'git'], true) && $repositoryBranch && ! $repositoryAccessDenied)
                    <div class="repo-picker">
                        <label for="repository-branch"><x-icon name="commit" /> {{ __('repository-workspace.branch') }}</label>
                        <select id="repository-branch" wire:change="selectRepositoryBranch($event.target.value)" wire:loading.attr="disabled" @disabled($editingRepositoryFile)>
                            @if (! in_array($repositoryBranch, array_column($repositoryBranches, 'name'), true))
                                <option value="{{ $repositoryBranch }}">{{ $repositoryBranch }}</option>
                            @endif
                            @foreach ($repositoryBranches as $branch)
                                <option value="{{ $branch['name'] }}" @selected($repositoryBranch === $branch['name'])>{{ $branch['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                @if ($repositoryBranch || $section === 'changes')
                    <button class="button button-quiet icon-action" type="button" wire:click="loadRepository" wire:loading.attr="disabled" @disabled($editingRepositoryFile) title="{{ __('repository-workspace.refresh') }}" aria-label="{{ __('repository-workspace.refresh') }}">
                        <x-icon name="refresh" />
                    </button>
                @else
                    <button class="button button-secondary" type="button" wire:click="loadRepository" wire:loading.attr="disabled" @disabled($editingRepositoryFile)>
                        {{ __('repository-workspace.load') }}
                    </button>
                @endif
            </div>
        @endif
    </header>

    <p class="sr-only" role="status" wire:loading>{{ __('repository-workspace.loading') }}</p>

    @if ($repositoryError)
        <div class="notice notice-error">
            <p role="alert">{{ $repositoryError }}</p>
            @if ($repositoryAccessDenied)
                <div class="repo-inline-actions">
                    <a class="inline-link" href="{{ route('dashboard', ['project' => $project?->id, 'panel' => 'settings']) }}#github-connection">{{ __('dashboard-panels.github.account_settings') }}</a>
                    <a class="inline-link" href="{{ route('docs.github-app') }}#approve">{{ __('dashboard-panels.project.get_repository_access') }}</a>
                </div>
            @endif
        </div>
    @endif
    @if ($repositoryNotice)
        <div class="notice notice-success" role="status">{{ $repositoryNotice }}</div>
    @endif

    @if ($section === 'changes' && $project)
        @include('partials.repository-changes')
    @elseif (! $project?->repository_url)
        <div class="repo-empty repo-card">
            <x-icon name="folder" />
            <p>{{ __('repository-workspace.'.($project ? 'connect_repository' : 'select_project')) }}</p>
            @if ($project)
                <div class="action-row">
                    <a class="button button-primary" href="{{ route('projects.workspace', [$project, 'runs', 'setup' => 'repository']) }}">{{ __('qa-workflow.repository_setup') }}</a>
                    <a class="text-link" href="{{ route('docs.github-app') }}">{{ __('repository-workspace.connection_guide') }}</a>
                </div>
            @endif
        </div>
    @elseif (! $repositoryAccessDenied)
        @if ($section === 'files' && (! $repositoryError || $repositoryTree !== [] || $repositoryFile !== null))
            @include('partials.repository-files')
        @elseif ($section === 'git')
            @include('partials.repository-history')
        @elseif ($section === 'pull-requests')
            @include('partials.repository-pull-requests')
        @endif
    @endif

    @if ($project?->repository_url)
        <footer class="repo-workspace-footer">
            <a class="text-link" href="{{ route('docs.github-app').'#permissions' }}">{{ __('repository-workspace.permissions_guide') }}</a>
        </footer>
    @endif
</section>
