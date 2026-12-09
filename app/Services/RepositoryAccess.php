<?php

namespace App\Services;

use App\Models\Project;
use App\Models\RepositoryAccessGrant;
use App\Models\User;
use App\Services\GitHub\GitHubAccount;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\RepositoryUrl;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Throwable;

class RepositoryAccess
{
    private const WORKSPACE_GRANT_SECONDS = 45;

    public function __construct(private GitHubAccount $github) {}

    public function assertAllowed(User $user, string $url): void
    {
        if (! $this->canView($user, $url)) {
            throw new AuthorizationException(__('repository-access.denied'));
        }
    }

    public function canView(User $user, string $url): bool
    {
        $repository = $this->canonicalRepository($url);
        if ($repository === null || ! $user->exists) {
            return false;
        }

        $stored = $this->storedDatabaseGrant($user, $repository);
        if ($stored !== null) {
            return $stored->can_read;
        }

        $live = $this->evaluateLive($user, $url, $repository);

        return $live['read'];
    }

    public function canWrite(User $user, string $url): bool
    {
        $repository = $this->canonicalRepository($url);
        if ($repository === null || ! $user->exists) {
            return false;
        }

        $stored = $this->storedDatabaseGrant($user, $repository);
        if ($stored !== null) {
            return $stored->can_read && $stored->can_write;
        }

        $live = $this->evaluateLive($user, $url, $repository);

        return $live['write'];
    }

    public function assertCanWrite(User $user, string $url): void
    {
        if (! $this->canWrite($user, $url)) {
            throw new AuthorizationException(__('repository-access.write_denied'));
        }
    }

    /**
     * Resolve dynamic repository access and full GitHub App permission grants for the workspace.
     *
     * @return array{
     *     read: bool,
     *     write: bool,
     *     full_access: bool,
     *     oauth_connected: bool,
     *     installation_id: ?int,
     *     installation_url: ?string,
     *     permissions: array<string, string>,
     *     missing_permissions: list<string>,
     *     pending_permissions: list<string>,
     *     user_can_write: bool,
     * }
     */
    public function workspaceGrants(User $user, string $url, bool $refresh = false): array
    {
        $repository = $this->canonicalRepository($url);
        $oauthConnected = $this->hasLinkedGitHub($user);
        if ($repository === null || ! $user->exists) {
            return $this->denied($oauthConnected);
        }

        $stored = $this->storedDatabaseGrant($user, $repository);
        if ($stored !== null) {
            return $this->grantPayload($stored, $oauthConnected);
        }

        if (! $oauthConnected || ! GitHubAccount::hasOAuthCredentials()) {
            return $this->denied(false);
        }

        if (! $refresh) {
            $cached = $this->storedGitHubGrant($user, $repository);
            if ($cached !== null
                && $cached->can_read
                && $cached->verified_at !== null
                && $cached->verified_at->gt(now()->subSeconds(self::WORKSPACE_GRANT_SECONDS))) {
                return $this->grantPayload($cached, true);
            }
        }

        return $this->evaluateLive($user, $url, $repository);
    }

    /**
     * Persist or update an explicit database-backed repository access grant.
     *
     * @param  array<string, string>|null  $appPermissions
     */
    public function grant(
        User $user,
        string $repositoryOrUrl,
        bool $write = false,
        ?array $appPermissions = null,
        ?int $installationId = null,
        ?string $installationUrl = null,
        string $source = 'database',
    ): RepositoryAccessGrant {
        $normalizedUrl = str_contains($repositoryOrUrl, '://')
            ? $repositoryOrUrl
            : 'https://github.com/'.ltrim($repositoryOrUrl, '/');
        $parsed = RepositoryUrl::parse($normalizedUrl);
        $canonical = strtolower($parsed['full_name']);

        $permissionsInput = $appPermissions ?? ($write
            ? GitHubAppClient::REQUIRED_PERMISSIONS
            : [
                'contents' => 'read',
                'pull_requests' => 'none',
                'checks' => 'none',
                'statuses' => 'none',
                'metadata' => 'read',
            ]);
        $evaluation = GitHubAppClient::evaluatePermissions($permissionsInput);

        return RepositoryAccessGrant::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'repository' => $canonical],
            [
                'installation_id' => $installationId,
                'can_read' => true,
                'can_write' => $write && $evaluation['can_write_contents'] && $evaluation['can_write_pull_requests'],
                'app_permissions' => $evaluation['permissions'],
                'missing_permissions' => $evaluation['missing_permissions'],
                'pending_permissions' => $evaluation['pending_permissions'],
                'pending_permissions_update' => $evaluation['pending_permissions'] !== [],
                'installation_url' => $installationUrl ?? GitHubAppClient::installationManageUrl($installationId),
                'source' => $source === 'github' ? 'github' : 'database',
                'verified_at' => now(),
            ],
        );
    }

    public function revoke(User $user, string $repositoryOrUrl): void
    {
        if (! $user->exists) {
            return;
        }
        $normalizedUrl = str_contains($repositoryOrUrl, '://')
            ? $repositoryOrUrl
            : 'https://github.com/'.ltrim($repositoryOrUrl, '/');
        $canonical = $this->canonicalRepository($normalizedUrl);
        if ($canonical === null) {
            return;
        }

        RepositoryAccessGrant::query()
            ->where('user_id', $user->getKey())
            ->where('repository', $canonical)
            ->delete();
    }

    public function clearGitHubGrants(User $user): void
    {
        if (! $user->exists) {
            return;
        }

        RepositoryAccessGrant::query()
            ->where('user_id', $user->getKey())
            ->where('source', 'github')
            ->delete();
    }

    public function syncUserProjects(User $user): void
    {
        if (! $user->exists) {
            return;
        }

        $repositories = Project::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('repository_url')
            ->pluck('repository_url')
            ->unique();

        foreach ($repositories as $url) {
            if (! is_string($url) || $url === '') {
                continue;
            }
            try {
                $this->workspaceGrants($user, $url, refresh: true);
            } catch (Throwable) {
                // Keep OAuth connection resilient if a project repository is not yet installed.
            }
        }
    }

    /**
     * Record verified installation permissions returned from live repository inspection.
     *
     * @param  array<string, mixed>  $inspection
     */
    public function syncVerifiedInspection(User $user, string $url, array $inspection, bool $userCanWrite): void
    {
        $repository = $this->canonicalRepository($url);
        if ($repository === null || ! $user->exists) {
            return;
        }

        $stored = $this->storedDatabaseGrant($user, $repository);
        if ($stored !== null) {
            return;
        }

        $missing = array_values(array_filter($inspection['missing_permissions'] ?? [], 'is_string'));
        $pending = array_values(array_filter($inspection['pending_permissions'] ?? [], 'is_string'));
        $permissions = is_array($inspection['permissions'] ?? null) ? $inspection['permissions'] : [];
        $canWrite = $userCanWrite
            && ($inspection['can_write_contents'] ?? false)
            && ($inspection['can_write_pull_requests'] ?? false)
            && ! ($inspection['archived'] ?? false)
            && ! ($inspection['disabled'] ?? false);

        RepositoryAccessGrant::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'repository' => $repository],
            [
                'installation_id' => is_int($inspection['installation_id'] ?? null) ? $inspection['installation_id'] : null,
                'can_read' => true,
                'can_write' => $canWrite,
                'app_permissions' => $permissions,
                'missing_permissions' => $missing,
                'pending_permissions' => $pending,
                'pending_permissions_update' => $pending !== [],
                'installation_url' => is_string($inspection['installation_url'] ?? null) ? $inspection['installation_url'] : null,
                'source' => 'github',
                'verified_at' => now(),
            ],
        );
    }

    public function storedGrantForProject(User $user, ?string $url): ?RepositoryAccessGrant
    {
        if (! $user->exists || ! is_string($url) || $url === '') {
            return null;
        }
        $repository = $this->canonicalRepository($url);
        if ($repository === null) {
            return null;
        }

        $databaseGrant = $this->storedDatabaseGrant($user, $repository);
        if ($databaseGrant !== null) {
            return $databaseGrant;
        }

        if (! $this->hasLinkedGitHub($user)) {
            return null;
        }

        return $this->storedGitHubGrant($user, $repository);
    }

    private function evaluateLive(User $user, string $url, string $repository): array
    {
        if (! $this->hasLinkedGitHub($user) || ! GitHubAccount::hasOAuthCredentials()) {
            return $this->denied(false);
        }

        $live = $this->github->repositoryPermissions($user, $url);
        $normalized = $this->normalizeLivePayload($live);

        if ($normalized['read'] || $normalized['installation_id'] !== null) {
            RepositoryAccessGrant::query()->updateOrCreate(
                ['user_id' => $user->getKey(), 'repository' => $repository],
                [
                    'installation_id' => $normalized['installation_id'],
                    'can_read' => $normalized['read'],
                    'can_write' => $normalized['write'],
                    'app_permissions' => $normalized['permissions'],
                    'missing_permissions' => $normalized['missing_permissions'],
                    'pending_permissions' => $normalized['pending_permissions'],
                    'pending_permissions_update' => $normalized['pending_permissions'] !== [],
                    'installation_url' => $normalized['installation_url'],
                    'source' => 'github',
                    'verified_at' => now(),
                ],
            );
        } else {
            RepositoryAccessGrant::query()
                ->where('user_id', $user->getKey())
                ->where('repository', $repository)
                ->where('source', 'github')
                ->delete();
        }

        return $normalized;
    }

    private function storedDatabaseGrant(User $user, string $repository): ?RepositoryAccessGrant
    {
        return RepositoryAccessGrant::query()
            ->where('user_id', $user->getKey())
            ->where('repository', $repository)
            ->where('source', 'database')
            ->first();
    }

    private function storedGitHubGrant(User $user, string $repository): ?RepositoryAccessGrant
    {
        return RepositoryAccessGrant::query()
            ->where('user_id', $user->getKey())
            ->where('repository', $repository)
            ->where('source', 'github')
            ->first();
    }

    private function hasLinkedGitHub(User $user): bool
    {
        return $user->exists
            && $user->github_id !== null
            && is_string($user->getRawOriginal('github_credentials'));
    }

    private function canonicalRepository(string $url): ?string
    {
        try {
            return strtolower(RepositoryUrl::parse($url)['full_name']);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $live
     * @return array{
     *     read: bool,
     *     write: bool,
     *     full_access: bool,
     *     oauth_connected: bool,
     *     installation_id: ?int,
     *     installation_url: ?string,
     *     permissions: array<string, string>,
     *     missing_permissions: list<string>,
     *     pending_permissions: list<string>,
     *     user_can_write: bool,
     * }
     */
    private function normalizeLivePayload(array $live): array
    {
        $read = (bool) ($live['read'] ?? false);
        $write = $read && (bool) ($live['write'] ?? false);
        $permissions = is_array($live['permissions'] ?? null) ? $live['permissions'] : [];
        $missing = is_array($live['missing_permissions'] ?? null)
            ? array_values(array_filter($live['missing_permissions'], 'is_string'))
            : [];
        $pending = is_array($live['pending_permissions'] ?? null)
            ? array_values(array_filter($live['pending_permissions'], 'is_string'))
            : [];

        return [
            'read' => $read,
            'write' => $write,
            'full_access' => (bool) ($live['full_access'] ?? ($write && $missing === [] && $pending === [])),
            'oauth_connected' => (bool) ($live['oauth_connected'] ?? true),
            'installation_id' => is_int($live['installation_id'] ?? null) ? $live['installation_id'] : null,
            'installation_url' => is_string($live['installation_url'] ?? null) ? $live['installation_url'] : GitHubAppClient::installationUrl(),
            'permissions' => $permissions,
            'missing_permissions' => $missing,
            'pending_permissions' => $pending,
            'user_can_write' => (bool) ($live['user_can_write'] ?? $write),
        ];
    }

    private function grantPayload(RepositoryAccessGrant $grant, bool $oauthConnected): array
    {
        $missing = is_array($grant->missing_permissions) ? array_values($grant->missing_permissions) : [];
        $pending = is_array($grant->pending_permissions) ? array_values($grant->pending_permissions) : [];

        return [
            'read' => $grant->can_read,
            'write' => $grant->can_read && $grant->can_write,
            'full_access' => $grant->hasFullAccess(),
            'oauth_connected' => $oauthConnected,
            'installation_id' => $grant->installation_id,
            'installation_url' => $grant->installation_url ?? GitHubAppClient::installationManageUrl($grant->installation_id),
            'permissions' => is_array($grant->app_permissions) ? $grant->app_permissions : [],
            'missing_permissions' => $missing,
            'pending_permissions' => $pending,
            'user_can_write' => $grant->can_write,
        ];
    }

    private function denied(bool $oauthConnected): array
    {
        return [
            'read' => false,
            'write' => false,
            'full_access' => false,
            'oauth_connected' => $oauthConnected,
            'installation_id' => null,
            'installation_url' => GitHubAppClient::installationUrl(),
            'permissions' => [],
            'missing_permissions' => array_keys(GitHubAppClient::REQUIRED_PERMISSIONS),
            'pending_permissions' => [],
            'user_can_write' => false,
        ];
    }
}
