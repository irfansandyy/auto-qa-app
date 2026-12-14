<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\User;
use App\Services\LocalTargetManager;
use App\Services\TargetPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class LocalhostTargetModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'autoqa.local_targets' => ['http://127.0.0.1:9000'],
            'autoqa.allow_loopback_localhost' => false,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => 'test-browser-worker-token-24',
        ]);
    }

    public function test_local_website_panel_only_offers_cloudflare_tunnel(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->assertSet('targetMode', 'local')
            ->assertSee('cloudflared tunnel --url http://localhost:3000')
            ->assertDontSee('ngrok')
            ->assertDontSee('localtunnel')
            ->assertDontSee('Direct Localhost');
    }

    public function test_cloudflare_quick_tunnel_is_saved_as_public_target(): void
    {
        $operator = User::factory()->create();
        $tunnelUrl = 'https://bright-fox.trycloudflare.com';

        $this->mock(TargetPolicy::class)
            ->shouldReceive('assertAllowed')
            ->once()
            ->with($tunnelUrl, 'public')
            ->andReturnTrue();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->set('name', 'Cloudflare local app')
            ->set('localTunnelUrl', $tunnelUrl)
            ->call('saveProject')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id,
            'name' => 'Cloudflare local app',
            'website_url' => $tunnelUrl,
            'target_mode' => 'public',
        ]);
    }

    public function test_local_website_rejects_non_cloudflare_tunnel_urls(): void
    {
        $operator = User::factory()->create();

        foreach ([
            'http://localhost:3000',
            'https://abc123.ngrok-free.app',
            'https://my-demo.loca.lt',
            'https://trycloudflare.com',
            'https://foo.trycloudflare.com.evil.com',
            'http://foo.trycloudflare.com',
            'https://foo.trycloudflare.com:8443',
            'https://user:password@foo.trycloudflare.com',
        ] as $url) {
            Livewire::actingAs($operator)->test(Dashboard::class)
                ->call('selectTargetMode', 'local')
                ->set('name', 'Rejected local app')
                ->set('localTunnelUrl', $url)
                ->call('saveProject')
                ->assertHasErrors('localTunnelUrl');
        }

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_probe_rejects_non_cloudflare_tunnel_without_http_request(): void
    {
        Http::fake();
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->set('localTunnelUrl', 'https://8.8.8.8/app')
            ->call('probeLocalTarget')
            ->assertSet('localProbe.ok', false)
            ->assertSet('localProbe.tone', 'warning');

        Http::assertNothingSent();
    }

    public function test_probe_accepts_a_cloudflare_tunnel(): void
    {
        Http::fake([
            'https://bright-fox.trycloudflare.com*' => Http::response('<html>OK</html>', 200),
        ]);

        $this->mock(TargetPolicy::class)
            ->shouldReceive('assertAllowed')
            ->once()
            ->with('https://bright-fox.trycloudflare.com', 'public')
            ->andReturnTrue();

        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->set('localTunnelUrl', 'https://bright-fox.trycloudflare.com')
            ->call('probeLocalTarget')
            ->assertSet('localProbe.ok', true)
            ->assertSet('localProbe.status', 200);
    }

    public function test_legacy_direct_localhost_project_requires_cloudflare_url_when_edited(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->local()->create([
            'website_url' => 'http://127.0.0.1:9000',
        ]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)
            ->assertSet('targetMode', 'local')
            ->assertSet('localPort', '9000')
            ->assertSee(__('ui.localhost_mode.legacy_direct_warning'))
            ->set('name', 'Migrated local app')
            ->call('saveProject')
            ->assertHasErrors('localTunnelUrl');

        $this->assertSame('http://127.0.0.1:9000', $project->fresh()->website_url);
        $this->assertSame('local', $project->fresh()->target_mode);
    }

    public function test_legacy_direct_localhost_project_can_be_migrated_to_cloudflare_tunnel(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->local()->create([
            'website_url' => 'http://127.0.0.1:9000',
        ]);
        $tunnelUrl = 'https://bright-fox.trycloudflare.com';

        $this->mock(TargetPolicy::class)
            ->shouldReceive('assertAllowed')
            ->once()
            ->with($tunnelUrl, 'public')
            ->andReturnTrue();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)
            ->set('localTunnelUrl', $tunnelUrl)
            ->call('saveProject')
            ->assertHasNoErrors();

        $project->refresh();
        $this->assertSame($tunnelUrl, $project->website_url);
        $this->assertSame('public', $project->target_mode);
    }

    public function test_only_cloudflare_quick_tunnels_are_detected_and_validated(): void
    {
        $manager = new LocalTargetManager;

        $this->assertSame('Cloudflare Tunnel', $manager->detectTunnelProvider('https://bright-fox.trycloudflare.com'));
        $this->assertNull($manager->detectTunnelProvider('https://abc123.ngrok-free.app/login'));
        $this->assertNull($manager->detectTunnelProvider('https://my-demo.loca.lt'));
        $this->assertNull($manager->detectTunnelProvider('https://example.com'));

        $this->assertTrue($manager->isCloudflareTunnelUrl('https://bright-fox.trycloudflare.com/login'));
        $this->assertFalse($manager->isCloudflareTunnelUrl('https://trycloudflare.com'));
        $this->assertFalse($manager->isCloudflareTunnelUrl('http://bright-fox.trycloudflare.com'));
        $this->assertFalse($manager->isCloudflareTunnelUrl('https://bright-fox.trycloudflare.com.evil.com'));
    }

    public function test_open_loopback_flag_allows_legacy_direct_localhost_while_blocking_private_and_metadata_ips(): void
    {
        config()->set('autoqa.local_targets', []);
        config()->set('autoqa.allow_loopback_localhost', true);

        $policy = new TargetPolicy;
        $policy->assertAllowed('http://localhost:3000/dashboard', 'local');
        $policy->assertAllowed('http://127.0.0.1:5173', 'local');
        $policy->assertAllowed('http://[::1]:8000', 'local');
        $this->addToAssertionCount(3);

        foreach ([
            'http://169.254.169.254/latest/meta-data/',
            'http://192.168.1.10:3000',
            'http://10.0.0.5:8080',
            'http://172.16.0.4:8000',
            'http://user:pass@localhost:3000',
        ] as $blockedUrl) {
            try {
                $policy->assertAllowed($blockedUrl, 'local');
                $this->fail("Expected {$blockedUrl} to be rejected in local mode.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_switching_back_to_hosted_mode_preserves_standard_public_project_flow(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->assertSet('targetMode', 'local')
            ->call('selectTargetMode', 'public')
            ->assertSet('targetMode', 'public')
            ->set('name', 'Hosted Staging')
            ->set('websiteUrl', 'https://8.8.8.8/live')
            ->call('saveProject')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id,
            'name' => 'Hosted Staging',
            'website_url' => 'https://8.8.8.8/live',
            'target_mode' => 'public',
        ]);
    }
}
