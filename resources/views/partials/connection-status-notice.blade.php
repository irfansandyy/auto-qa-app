@if ($connection)
    @php
        $connectionReady = ($connection['ready'] ?? false) === true
            || (($connection['ok'] ?? false) === true && (($connection['can_push'] ?? false) || blank($repositoryUrl ?? null)));
        $missingPerms = is_array($connection['missing_permissions'] ?? null) ? $connection['missing_permissions'] : [];
        $pendingPerms = is_array($connection['pending_permissions'] ?? null) ? $connection['pending_permissions'] : [];
        $noticeTone = $connectionReady ? 'notice-success' : (! ($connection['ok'] ?? false) ? 'notice-error' : 'notice-warning');
    @endphp
    <div class="notice {{ $noticeTone }}" role="status">
        <p>{{ $connection['message'] }}</p>

        @if ($missingPerms !== [])
            <p class="connection-permission-heading">{{ __('ui.missing_permissions_heading') }}</p>
            <ul class="connection-permission-list">
                @foreach ($missingPerms as $perm)
                    <li>{{ __('messages.github_permissions.'.$perm) }}</li>
                @endforeach
            </ul>
        @endif

        @if ($pendingPerms !== [])
            <p class="connection-permission-heading">{{ __('ui.pending_permissions_heading') }}</p>
            <ul class="connection-permission-list">
                @foreach ($pendingPerms as $perm)
                    <li>{{ __('messages.github_permissions.'.$perm) }}</li>
                @endforeach
            </ul>
        @endif

        @if (! $connectionReady && filled($repositoryUrl ?? null))
            <div class="connection-action-row">
                @if (filled($connection['action_url'] ?? null))
                    <a class="button button-secondary button-compact" href="{{ $connection['action_url'] }}" target="_blank" rel="noopener noreferrer">
                        {{ $pendingPerms !== [] && $missingPerms === [] ? __('ui.approve_permissions_on_github') : __('ui.grant_permissions_on_github') }}
                    </a>
                @endif
                @if (! empty($connection['needs_repository_grant']) && config('github.client_id') && config('github.client_secret'))
                    <a class="inline-link" href="{{ route('dashboard', ['panel' => 'settings']) }}#github-connection">{{ __('dashboard-panels.github.account_settings') }}</a>
                @endif
                <button class="inline-link" type="button" wire:click="checkConnection" wire:loading.attr="disabled" wire:target="checkConnection">
                    <span wire:loading.remove wire:target="checkConnection">{{ __('ui.recheck_connection') }}</span>
                    <span wire:loading wire:target="checkConnection">{{ __('ui.checking_access') }}</span>
                </button>
                @if (! empty($connection['needs_repository_grant']))
                    <a class="inline-link" href="{{ route('docs.github-app') }}#approve">{{ __('dashboard-panels.project.get_repository_access') }}</a>
                @endif
            </div>
        @endif

        @if (filled($connection['head_sha'] ?? null))
            <dl class="connection-details">
                @if (filled($connection['branch'] ?? null))
                    <div>
                        <dt>{{ __('ui.base_branch') }}</dt>
                        <dd><code>{{ $connection['branch'] }}</code></dd>
                    </div>
                @endif
                <div>
                    <dt>{{ __('dashboard-panels.runs.branch_head') }}</dt>
                    <dd><code>{{ $connection['head_sha'] }}</code></dd>
                </div>
            </dl>
        @endif
    </div>
@endif
