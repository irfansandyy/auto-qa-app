<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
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

    public function test_open_loopback_flag_allows_any_loopback_port_while_blocking_private_and_metadata_ips(): void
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

    public function test_public_mode_remains_unchanged_even_when_open_loopback_flag_is_enabled(): void
    {
        config()->set('autoqa.allow_loopback_localhost', true);

        $this->expectException(InvalidArgumentException::class);
        (new TargetPolicy)->assertAllowed('http://localhost:3000', 'public');
    }

    public function test_direct_localhost_ui_builds_url_from_presets_and_saves_local_project(): void
    {
        config()->set('app.url', 'http://127.0.0.1:8000');
        config()->set('autoqa.allow_loopback_localhost', true);
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->assertSet('targetMode', 'local')
            ->assertSet('localAccessMethod', 'direct')
            ->call('applyLocalPortPreset', '5173')
            ->assertSet('localPort', '5173')
            ->assertSet('websiteUrl', 'http://localhost:5173')
            ->set('localHost', '127.0.0.1')
            ->set('localPath', '/login')
            ->assertSet('websiteUrl', 'http://127.0.0.1:5173/login')
            ->set('name', 'Local Vite App')
            ->call('saveProject')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id,
            'name' => 'Local Vite App',
            'website_url' => 'http://127.0.0.1:5173/login',
            'target_mode' => 'local',
        ]);
    }

    public function test_remote_deployment_defaults_localhost_mode_to_tunnel_and_generates_commands(): void
    {
        config()->set('app.url', 'https://trace-agentic.southeastasia.cloudapp.azure.com');
        config()->set('autoqa.allow_loopback_localhost', false);
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->assertSet('targetMode', 'local')
            ->assertSet('localAccessMethod', 'tunnel')
            ->call('applyLocalPortPreset', '8000')
            ->assertSee('cloudflared tunnel --url http://localhost:8000')
            ->assertSee('ngrok http 8000')
            ->assertSee('npx localtunnel --port 8000');
    }

    public function test_tunnel_mode_rejects_raw_localhost_url_and_saves_valid_public_tunnel_as_public_target(): void
    {
        config()->set('app.url', 'https://trace-agentic.southeastasia.cloudapp.azure.com');
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->call('selectLocalAccessMethod', 'tunnel')
            ->set('name', 'Tester Local App')
            ->set('localTunnelUrl', 'http://localhost:3000')
            ->call('saveProject')
            ->assertHasErrors('localTunnelUrl');

        $this->assertDatabaseCount('projects', 0);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->call('selectLocalAccessMethod', 'tunnel')
            ->set('name', 'Tester Tunnel App')
            ->set('localTunnelUrl', 'https://8.8.8.8/demo')
            ->call('saveProject')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id,
            'name' => 'Tester Tunnel App',
            'website_url' => 'https://8.8.8.8/demo',
            'target_mode' => 'public',
        ]);
    }

    public function test_probe_checks_allowed_local_target_and_blocks_disallowed_targets_without_http_requests(): void
    {
        Http::fake([
            'http://127.0.0.1:9000*' => Http::response('<html>OK</html>', 200),
            'https://8.8.8.8/*' => Http::response('<html>Tunnel OK</html>', 200),
        ]);

        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->call('selectLocalAccessMethod', 'direct')
            ->set('websiteUrl', 'http://127.0.0.1:9999')
            ->call('probeLocalTarget')
            ->assertSet('localProbe.ok', false)
            ->assertSet('localProbe.tone', 'warning');

        Http::assertNothingSent();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->call('selectLocalAccessMethod', 'direct')
            ->set('websiteUrl', 'http://127.0.0.1:9000')
            ->call('probeLocalTarget')
            ->assertSet('localProbe.ok', true)
            ->assertSet('localProbe.status', 200);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectTargetMode', 'local')
            ->call('selectLocalAccessMethod', 'tunnel')
            ->set('localTunnelUrl', 'https://8.8.8.8/app')
            ->call('probeLocalTarget')
            ->assertSet('localProbe.ok', true)
            ->assertSet('localProbe.status', 200);
    }

    public function test_detects_known_tunnel_providers(): void
    {
        $manager = new LocalTargetManager;

        $this->assertSame('Cloudflare Tunnel', $manager->detectTunnelProvider('https://bright-fox.trycloudflare.com'));
        $this->assertSame('ngrok', $manager->detectTunnelProvider('https://abc123.ngrok-free.app/login'));
        $this->assertSame('Localtunnel', $manager->detectTunnelProvider('https://my-demo.loca.lt'));
        $this->assertNull($manager->detectTunnelProvider('https://example.com'));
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
