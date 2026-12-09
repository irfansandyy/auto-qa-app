<?php

namespace Tests\Feature;

use App\Models\RepositoryAccessGrant;
use App\Models\User;
use App\Services\GitHub\GitHubAccount;
use App\Services\GitHub\GitHubAppClient;
use App\Services\RepositoryAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class RepositoryAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_denies_repository_access_when_no_database_or_github_grant_exists(): void
    {
        $user = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage(__('repository-access.denied'));

        app(RepositoryAccess::class)->assertAllowed($user, 'https://github.com/example/private-repository');
    }

    public function test_allows_only_the_canonical_repository_explicitly_granted_to_that_user(): void
    {
        $user = User::factory()->create();
        app(RepositoryAccess::class)->grant($user, 'Example/Repository');

        app(RepositoryAccess::class)->assertAllowed($user, 'https://github.com/EXAMPLE/repository.git/');

        $this->assertDatabaseHas('repository_access_grants', [
            'user_id' => $user->id,
            'repository' => 'example/repository',
            'can_read' => true,
            'can_write' => false,
            'source' => 'database',
        ]);
        Http::assertNothingSent();
    }

    public function test_does_not_inherit_another_users_repository_grant(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        app(RepositoryAccess::class)->grant($owner, 'example/private-repository', write: true);

        $this->expectException(AuthorizationException::class);

        app(RepositoryAccess::class)->assertAllowed($other, 'https://github.com/example/private-repository');
    }

    public function test_granted_user_cannot_access_a_different_repository_under_the_same_github_owner(): void
    {
        $user = User::factory()->create();
        app(RepositoryAccess::class)->grant($user, 'example/approved-repository');

        $this->expectException(AuthorizationException::class);

        app(RepositoryAccess::class)->assertAllowed($user, 'https://github.com/example/private-repository');
    }

    public function test_malformed_repository_strings_are_rejected_when_creating_grants(): void
    {
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        app(RepositoryAccess::class)->grant($user, 'example/*');
    }

    public function test_invalid_repository_urls_are_denied_without_contacting_github(): void
    {
        $user = User::factory()->create();
        app(RepositoryAccess::class)->grant($user, 'example/private-repository');

        $this->expectException(AuthorizationException::class);

        app(RepositoryAccess::class)->assertAllowed($user, 'https://github.com/example/private-repository?access=other');
    }

    public function test_revoking_a_grant_takes_effect_on_the_next_access_check(): void
    {
        $user = User::factory()->create();
        $access = app(RepositoryAccess::class);
        $access->grant($user, 'example/private-repository', write: true);
        $access->assertAllowed($user, 'https://github.com/example/private-repository');
        $this->assertTrue($access->canWrite($user, 'https://github.com/example/private-repository'));

        $access->revoke($user, 'https://github.com/example/private-repository');

        $this->expectException(AuthorizationException::class);

        $access->assertAllowed($user, 'https://github.com/example/private-repository');
    }

    public function test_denial_message_supports_bahasa_indonesia(): void
    {
        $user = User::factory()->create();
        app()->setLocale('id');

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Akun TRACE Anda belum memiliki akses ke repositori ini.');

        app(RepositoryAccess::class)->assertAllowed($user, 'https://github.com/example/private-repository');
    }

    public function test_workspace_grants_reuse_reads_within_window_check_writes_live_and_clear_on_disconnect(): void
    {
        $url = 'https://github.com/example/private-repository';
        config(['github.client_id' => 'test-app', 'github.client_secret' => 'test-secret']);
        $user = User::factory()->create();
        $user->forceFill(['github_id' => 123, 'github_credentials' => ['token' => 'synthetic']])->save();
        $this->mock(GitHubAccount::class)->shouldReceive('repositoryPermissions')->twice()->with($user, $url)->andReturn(
            [
                'read' => true,
                'write' => true,
                'full_access' => true,
                'oauth_connected' => true,
                'installation_id' => 42,
                'installation_url' => 'https://github.com/settings/installations/42',
                'permissions' => GitHubAppClient::REQUIRED_PERMISSIONS,
                'missing_permissions' => [],
                'pending_permissions' => [],
                'user_can_write' => true,
            ],
            [
                'read' => true,
                'write' => false,
                'full_access' => false,
                'oauth_connected' => true,
                'installation_id' => 42,
                'installation_url' => 'https://github.com/settings/installations/42',
                'permissions' => ['contents' => 'read', 'metadata' => 'read'],
                'missing_permissions' => ['contents', 'pull_requests', 'checks', 'statuses'],
                'pending_permissions' => [],
                'user_can_write' => false,
            ],
        );
        $access = app(RepositoryAccess::class);

        $initial = $access->workspaceGrants($user, $url);
        $this->assertTrue($initial['read']);
        $this->assertTrue($initial['write']);
        $this->assertTrue($initial['full_access']);
        $this->assertTrue($access->workspaceGrants($user, $url.'.git')['read']);
        $this->assertFalse($access->canWrite($user, $url));

        $user->forceFill(['github_id' => null, 'github_credentials' => null])->save();
        $access->clearGitHubGrants($user);
        $after = $access->workspaceGrants($user, $url);
        $this->assertFalse($after['read']);
        $this->assertFalse($after['write']);
        $this->assertFalse($after['full_access']);
    }

    public function test_workspace_stops_reusing_a_github_grant_after_its_short_check_window(): void
    {
        $url = 'https://github.com/example/private-repository';
        config(['github.client_id' => 'test-app', 'github.client_secret' => 'test-secret']);
        $user = User::factory()->create();
        $user->forceFill(['github_id' => 123, 'github_credentials' => ['token' => 'synthetic']])->save();
        $this->mock(GitHubAccount::class)->shouldReceive('repositoryPermissions')->twice()->with($user, $url)->andReturn(
            ['read' => true, 'write' => false, 'full_access' => false],
            ['read' => false, 'write' => false, 'full_access' => false],
        );
        $access = app(RepositoryAccess::class);

        $this->assertTrue($access->workspaceGrants($user, $url)['read']);
        $this->travel(46)->seconds();
        $this->assertFalse($access->workspaceGrants($user, $url)['read']);
        $this->assertSame(0, RepositoryAccessGrant::query()->where('user_id', $user->id)->where('source', 'github')->count());
    }
}
