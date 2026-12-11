<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\NativeRepair;
use App\Services\QaAgent;
use App\Services\RepositoryAccess;
use App\Services\RuleExecution;
use App\Services\TargetPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TraceWorkflowImprovementsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const REPOSITORY = 'https://github.com/example/trace-app';

    private const SHA = 'cccccccccccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function test_check_connection_rejects_partial_github_permissions_and_lists_missing_or_pending_details(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->publishing()->create(['repository_url' => self::REPOSITORY]);
        app(RepositoryAccess::class)->grant($owner, 'example/trace-app', write: true);

        $this->mock(TargetPolicy::class)->shouldReceive('assertAllowed')->twice();
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('inspectRepository')->once()->with(self::REPOSITORY)->andReturn([
            'owner' => 'example',
            'name' => 'trace-app',
            'full_name' => 'example/trace-app',
            'default_branch' => 'main',
            'head_sha' => self::SHA,
            'installation_id' => 77,
            'installation_url' => 'https://github.com/settings/installations/77',
            'permissions' => ['contents' => 'write', 'pull_requests' => 'none', 'checks' => 'none', 'statuses' => 'none', 'metadata' => 'read'],
            'missing_permissions' => ['pull_requests', 'checks', 'statuses'],
            'pending_permissions' => [],
            'all_permissions_granted' => false,
            'can_write_contents' => true,
            'can_write_pull_requests' => false,
            'can_read_checks' => false,
            'can_read_statuses' => false,
            'can_read_metadata' => true,
            'archived' => false,
            'disabled' => false,
            'can_push' => false,
        ]);

        Livewire::actingAs($owner)->test(Dashboard::class)
            ->call('checkConnection')
            ->assertSet('connection.ok', true)
            ->assertSet('connection.ready', false)
            ->assertSet('connection.can_push', false)
            ->assertSet('connection.missing_permissions', ['pull_requests', 'checks', 'statuses'])
            ->assertSee(__('messages.connection_missing_permissions'))
            ->assertSee(__('messages.github_permissions.pull_requests'))
            ->assertSee('https://github.com/settings/installations/77');

        $github->shouldReceive('inspectRepository')->once()->with(self::REPOSITORY)->andThrow(new \RuntimeException('Contents permission required'));
        $github->shouldReceive('installationSummaryForRepository')->once()->with(self::REPOSITORY)->andReturn([
            'id' => 77,
            'installation_url' => 'https://github.com/settings/installations/77',
            'permissions' => ['contents' => 'none', 'pull_requests' => 'none', 'checks' => 'none', 'statuses' => 'none', 'metadata' => 'read'],
            'missing_permissions' => [],
            'pending_permissions' => ['contents', 'pull_requests', 'checks', 'statuses'],
            'all_missing' => ['contents', 'pull_requests', 'checks', 'statuses'],
            'all_granted' => false,
            'can_write_contents' => false,
            'can_write_pull_requests' => false,
            'can_read_checks' => false,
            'can_read_statuses' => false,
            'can_read_metadata' => true,
        ]);

        Livewire::actingAs($owner)->test(Dashboard::class)
            ->call('editProject', $project->id)
            ->call('checkConnection')
            ->assertSet('connection.ready', false)
            ->assertSet('connection.pending_permissions', ['contents', 'pull_requests', 'checks', 'statuses'])
            ->assertSee(__('messages.connection_pending_approval'))
            ->assertSee(__('ui.approve_permissions_on_github'));
    }

    public function test_settings_hides_oauth_callback_url_while_backend_oauth_keeps_internal_callback(): void
    {
        config([
            'app.url' => 'https://trace.example.test',
            'github.client_id' => 'client-id',
            'github.client_secret' => 'client-secret',
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard', ['panel' => 'settings']))
            ->assertOk()
            ->assertDontSee('github-callback-url')
            ->assertDontSee('/settings/github/callback')
            ->assertSee(__('dashboard-panels.github.permissions_upfront'));

        $response = $this->actingAs($user)->post(route('settings.github.connect'));
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('https://trace.example.test/settings/github/callback', $query['redirect_uri']);
    }

    public function test_workspace_surfaces_connection_check_defaults_check_and_fix_and_shows_live_progress(): void
    {
        config([
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => str_repeat('t', 32),
        ]);
        $owner = User::factory()->create([
            'model_provider' => 'openai',
            'model_name' => 'gpt-fixture',
            'model_api_key' => 'fixture-key-123',
        ]);
        app(RepositoryAccess::class)->grant($owner, 'example/trace-app', write: true);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'repository_url' => self::REPOSITORY,
        ]);
        $run = QaRun::factory()->for($project)->create([
            'status' => 'testing',
            'advanced' => true,
            'run_mode' => QaRun::CHECK_AND_FIX,
            'started_at' => now()->subSeconds(32),
            'qa_sectors' => ['security', 'ui', 'backend'],
            'report' => [
                'progress' => [
                    'stage' => 'auditing_source',
                    'activity' => 'Auditing repository source, configuration, and dependency advisories.',
                    'percent' => 58,
                    'pages_audited' => 2,
                    'files_audited' => 4,
                ],
            ],
        ]);
        $run->steps()->create(['sequence' => 1, 'kind' => 'start', 'summary' => 'Started browser session.']);

        Livewire::actingAs($owner)->test(Dashboard::class)
            ->assertSet('runMode', QaRun::CHECK_AND_FIX)
            ->assertSee(__('ui.connection_states.ready'))
            ->assertSee(__('ui.check_connection'))
            ->assertSee('run-progress-panel')
            ->assertSee('Auditing repository source, configuration, and dependency advisories.')
            ->assertSee(__('ui.run_progress.stages.auditing_source'))
            ->assertSee('2 pages audited')
            ->assertSee('4 files audited')
            ->call('switchToChecksOnly')
            ->assertSet('runMode', QaRun::CHECKS_ONLY)
            ->call('resetRunSetup')
            ->assertSet('runMode', QaRun::CHECK_AND_FIX);
    }

    public function test_rule_execution_excludes_guidance_only_noise_and_runs_guided_browser_audits_across_sectors(): void
    {
        $sectors = ['security', 'ui', 'ux', 'performance', 'backend'];
        $snapshot = app(RuleExecution::class)->snapshot($sectors, [
            ['id' => 'architecture.module-boundaries', 'sector' => 'architecture'],
        ]);
        $this->assertArrayNotHasKey('architecture.module-boundaries', $snapshot);
        $this->assertArrayHasKey('security.tls-required', $snapshot);
        $this->assertArrayHasKey('performance.navigation-budget', $snapshot);

        $owner = User::factory()->create([
            'model_provider' => 'openai',
            'model_name' => 'gpt-fixture',
            'model_api_key' => 'fixture-key-123',
        ]);
        $project = Project::factory()->for($owner)->local()->create([
            'website_url' => 'http://127.0.0.1:9000',
            'repository_url' => null,
            'qa_sectors' => $sectors,
        ]);
        config([
            'autoqa.local_targets' => ['http://127.0.0.1:9000'],
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => str_repeat('t', 32),
        ]);
        Queue::fake([ExecuteQaRun::class]);
        Livewire::actingAs($owner)->test(Dashboard::class)
            ->set('runGuidance', 'Check main landing page.')
            ->call('startRun')
            ->assertHasNoErrors();
        $run = $project->runs()->sole();

        $homeUrl = 'http://127.0.0.1:9000';
        $aboutUrl = 'http://127.0.0.1:9000/about';
        $homeSnapshot = [
            'url' => $homeUrl,
            'document_status' => 200,
            'title' => 'Home',
            'text' => 'Welcome',
            'elements' => [
                ['id' => 'e1', 'tag' => 'a', 'role' => 'link', 'label' => 'About', 'text' => 'About', 'read_only_url' => $aboutUrl],
            ],
        ];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-1', 'snapshot' => $homeSnapshot]);
        $browser->shouldReceive('act')->once()->with('guided-1', ['tool' => 'inspect_qa', 'sectors' => ['security', 'ui', 'ux', 'performance']])
            ->andReturn([
                'snapshot' => $homeSnapshot,
                'frontend' => [
                    'viewports' => ['desktop' => ['width' => 1440, 'horizontal_overflow_px' => 0], 'mobile' => ['width' => 390, 'horizontal_overflow_px' => 0]],
                    'controls_without_labels' => 0,
                    'findings' => [],
                ],
                'hardening' => ['https' => false, 'nosniff' => true, 'frame_restriction' => true],
                'performance' => ['response_start_ms' => 120, 'dom_content_loaded_ms' => 450, 'resource_count' => 8, 'measured_transfer_bytes' => 32000],
            ]);
        $browser->shouldReceive('act')->once()->with('guided-1', ['tool' => 'follow_link', 'url' => $aboutUrl, 'id' => 'e1'])
            ->andReturn([
                'snapshot' => ['url' => $aboutUrl, 'document_status' => 200, 'has_visible_content' => true],
                'assertion' => ['type' => 'link', 'passed' => true, 'navigated' => true],
            ]);
        $browser->shouldReceive('guidedEvents')->once()->with('guided-1')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-1')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturn([
            'assistant' => 'done',
            'calls' => [['id' => 'call_1', 'name' => 'finish_qa', 'arguments' => ['summary' => 'All checked pages rendered cleanly.']]],
        ]);

        app(QaAgent::class)->run($run->id);

        $run->refresh();
        $this->assertSame('report_ready', $run->status, $run->error ?? '');
        $this->assertSame('reviewed', $run->report['audit']['frontend']['status']);
        $this->assertSame('reviewed', $run->report['audit']['hardening']['status']);
        $this->assertSame('reviewed', $run->report['audit']['performance']['status']);
        foreach (['ui', 'ux', 'performance'] as $sector) {
            $this->assertSame('reviewed', $run->report['audit']['sectors'][$sector]['status']);
        }
        $this->assertSame('partial', $run->report['audit']['sectors']['security']['status']);
        $this->assertSame('partial', $run->report['audit']['sectors']['backend']['status']);
        $this->assertSame('skipped', $run->report['rule_results']['security.tls-required']['status']);
        $this->assertSame('local_tls', $run->report['rule_results']['security.tls-required']['reason']);
        $this->assertSame('skipped', $run->report['rule_results']['security.production-debug']['status']);
        $this->assertSame('no_repository', $run->report['rule_results']['security.production-debug']['reason']);
        $this->assertSame('passed', $run->report['rule_results']['ui.responsive-reflow']['status']);
        $this->assertSame('passed', $run->report['rule_results']['ux.visible-link-destination']['status']);
        $this->assertSame('passed', $run->report['rule_results']['performance.navigation-budget']['status']);
        $this->assertSame('passed', $run->report['rule_results']['backend.page-http-response']['status']);
        $this->assertSame([], array_filter($run->report['rule_results'], fn (array $rule): bool => ($rule['status'] ?? null) === 'guidance_only'));
    }

    public function test_native_repair_prioritizes_code_findings_over_lockfile_advisories_and_suggests_paths(): void
    {
        $owner = User::factory()->create(['model_provider' => 'openai', 'model_name' => 'gpt-fixture', 'model_api_key' => 'fixture-key']);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'repository_url' => self::REPOSITORY,
            'deployed_sha' => self::SHA,
        ]);
        $run = QaRun::factory()->for($project)->create(['base_sha' => self::SHA, 'run_mode' => QaRun::CHECK_AND_FIX]);
        $run->findings()->createMany([
            ['title' => 'Advisory 1', 'severity' => 'high', 'status' => 'needs_review', 'expected' => 'Update dep', 'actual' => 'Old lockfile', 'evidence' => ['category' => 'dependency', 'sector' => 'security']],
            ['title' => 'Hard-coded debug true', 'severity' => 'high', 'status' => 'needs_review', 'expected' => 'Debug off', 'actual' => 'debug=true', 'evidence' => ['category' => 'security', 'sector' => 'security', 'path' => 'config/app.php', 'rule' => 'debug_default']],
            ['title' => 'Horizontal overflow on mobile', 'severity' => 'medium', 'status' => 'observed', 'expected' => 'Fits 390px', 'actual' => '24 px overflow', 'evidence' => ['category' => 'frontend', 'sector' => 'ui', 'code' => 'horizontal_overflow']],
            ['title' => 'Progress bar discrepancy', 'severity' => 'medium', 'status' => 'observed', 'expected' => 'Matches completed tasks', 'actual' => 'Stays at 0%', 'evidence' => [
                'sector' => 'backend',
                'rule' => 'model_observed_defect',
                'root_cause_analysis' => 'Progress counter uses stale computed array.',
                'suggested_code_fix' => 'Recalculate completedCount after status update.',
            ]],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $tree = [
            ['path' => 'resources/views/home.blade.php', 'size' => 120],
            ['path' => 'app/Http/Controllers/HomeController.php', 'size' => 200],
        ];
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $titles = array_column($decoded['findings'], 'title');
            $this->assertSame('Progress bar discrepancy', $titles[0]);
            $this->assertSame('Horizontal overflow on mobile', $titles[1]);
            $this->assertSame('Hard-coded debug true', $titles[2]);
            $this->assertContains('Advisory 1', $titles);
            $this->assertGreaterThan(2, array_search('Advisory 1', $titles, true));
            $this->assertSame('Progress counter uses stale computed array.', $decoded['findings'][0]['evidence']['root_cause_analysis']);
            $this->assertSame('Recalculate completedCount after status update.', $decoded['findings'][0]['evidence']['suggested_code_fix']);
            $this->assertContains('resources/views/home.blade.php', $decoded['repository_paths']);
            $this->assertContains('app/Http/Controllers/HomeController.php', $decoded['repository_paths']);

            return ['assistant' => 'a1', 'calls' => [['id' => 'c1', 'name' => 'read_source', 'arguments' => ['path' => 'app/HomeController.php']]]];
        });
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history): array {
            $toolOutput = $history[0]['results'][0]['output'];
            $this->assertSame('path_unavailable', $toolOutput['code']);
            $this->assertSame(['app/Http/Controllers/HomeController.php'], $toolOutput['suggestions']);

            return ['assistant' => 'a2', 'calls' => [['id' => 'c2', 'name' => 'finish_repair', 'arguments' => ['diagnosis' => 'Checked.', 'finding_ids' => []]]]];
        });

        app(NativeRepair::class)->propose($run, $model, $tree, [], fn () => null, fn () => ['status' => 'pending']);
    }

    public function test_native_repair_preserves_already_read_paths_on_fallback_and_reports_provider_timeout(): void
    {
        $owner = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'repository_url' => self::REPOSITORY,
            'deployed_sha' => self::SHA,
        ]);
        $run = QaRun::factory()->for($project)->create(['base_sha' => self::SHA, 'run_mode' => QaRun::CHECK_AND_FIX]);
        $run->findings()->create([
            'title' => 'Progress bar defect',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'Updates cleanly',
            'actual' => 'Stays stale',
            'evidence' => ['sector' => 'backend', 'rule' => 'model_observed_defect'],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readFiles')->once()->andReturn(['app/Http/Controllers/HomeController.php' => "<?php\nclass HomeController {}\n"]);
        $tree = [['path' => 'app/Http/Controllers/HomeController.php', 'size' => 30]];

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 'a1',
            'calls' => [['id' => 'c1', 'name' => 'read_source', 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php']]],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andThrow(new \RuntimeException('Model timed out', 0));
        $model->shouldReceive('switchToolFallback')->once()->andReturnTrue();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['app/Http/Controllers/HomeController.php'], $decoded['already_read_paths']);
            $this->assertSame('read_source', $decoded['completed_tool_actions'][0]['tool']);

            throw new \RuntimeException('Senopati timed out');
        });
        $model->shouldReceive('toolFailure')->once()->andReturn('timeout');

        $result = app(NativeRepair::class)->propose($run, $model, $tree, [], fn () => null, fn () => ['status' => 'pending']);

        $this->assertSame([], $result['files']);
        $this->assertSame('provider_timeout', $result['reason']);
    }

    public function test_guided_browser_review_uses_configured_1200s_and_2400s_time_budgets(): void
    {
        config([
            'autoqa.browser_review_timeout' => 1200,
            'autoqa.browser_review_extended_timeout' => 2400,
        ]);

        $owner = User::factory()->create([
            'model_provider' => 'openai',
            'model_name' => 'gpt-fixture',
            'model_api_key' => 'fixture-key-123',
        ]);
        $project = Project::factory()->for($owner)->local()->create([
            'website_url' => 'http://127.0.0.1:9000',
            'repository_url' => null,
        ]);
        $snapshot = [
            'url' => 'http://127.0.0.1:9000',
            'document_status' => 200,
            'title' => 'Home',
            'text' => 'Welcome',
            'elements' => [],
        ];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->times(3)->andReturn(['session_id' => 'guided-budget', 'snapshot' => $snapshot]);
        $browser->shouldReceive('guidedEvents')->times(3)->with('guided-budget')->andReturn([]);
        $browser->shouldReceive('close')->times(3)->with('guided-budget')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->times(3)->andReturnSelf();
        $model->shouldReceive('toolTurn')->times(3)->andReturn([
            'assistant' => 'done',
            'calls' => [['id' => 'call_1', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Done.']]],
        ]);

        $standardRun = QaRun::factory()->for($project)->create(['review_depth' => 'standard']);
        $extendedRun = QaRun::factory()->for($project)->create(['review_depth' => 'extended']);

        $standard = app(GuidedBrowserReview::class)->review($standardRun, static fn () => null, static fn () => null);
        $extended = app(GuidedBrowserReview::class)->review($extendedRun, static fn () => null, static fn () => null);

        config()->set('autoqa.browser_review_timeout', 15);
        $clamped = app(GuidedBrowserReview::class)->review($standardRun, static fn () => null, static fn () => null);

        $this->assertSame(1200, $standard['budget']['time_limit_seconds']);
        $this->assertSame(2400, $extended['budget']['time_limit_seconds']);
        $this->assertSame(60, $clamped['budget']['time_limit_seconds']);
    }

    public function test_native_repair_preserves_tool_error_lessons_across_fallback_and_maps_unavailable_to_provider_unavailable(): void
    {
        $owner = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'repository_url' => self::REPOSITORY,
            'deployed_sha' => self::SHA,
        ]);
        $run = QaRun::factory()->for($project)->create(['base_sha' => self::SHA, 'run_mode' => QaRun::CHECK_AND_FIX]);
        $run->findings()->create([
            'title' => 'Sort regression',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'Chronological order',
            'actual' => 'Alphabetical order',
            'evidence' => ['sector' => 'backend', 'rule' => 'model_observed_defect'],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readFiles')->zeroOrMoreTimes()->andReturn([]);
        $tree = [['path' => 'app/Http/Controllers/HomeController.php', 'size' => 30]];

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 'a1',
            'calls' => [
                ['id' => 'c1', 'name' => 'read_source', 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php', 'lines' => 900]],
                ['id' => 'c2', 'name' => 'search_source', 'arguments' => ['query' => '', 'paths' => ['app/Http/Controllers/HomeController.php']]],
                ['id' => 'c3', 'name' => 'stage_edit', 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php', 'before' => 'a', 'after' => 'b', 'finding_ids' => [999]]],
                ['id' => 'c4', 'name' => 'verify_candidate', 'arguments' => []],
                ['id' => 'c5', 'name' => 'read_source', 'arguments' => ['path' => 'app/Missing.php']],
                ['id' => 'c6', 'name' => 'unknown_tool_call', 'arguments' => []],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andThrow(new \RuntimeException('Model temporarily unavailable', 503));
        $model->shouldReceive('switchToolFallback')->once()->andReturnTrue();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(5, $decoded['recent_tool_error_lessons']);
            $this->assertSame(['invalid_arguments', 'invalid_finding_ids', 'empty_candidate', 'path_unavailable', 'unknown_tool'], array_column($decoded['recent_tool_error_lessons'], 'code'));

            throw new \RuntimeException('Fallback model temporarily unavailable', 503);
        });
        $model->shouldReceive('toolFailure')->once()->andReturn('unavailable');

        $result = app(NativeRepair::class)->propose($run, $model, $tree, [], fn () => null, fn () => ['status' => 'pending']);

        $this->assertSame([], $result['files']);
        $this->assertSame('provider_unavailable', $result['reason']);
        $this->assertNotSame('qa-workflow.repair_reasons.provider_unavailable', __('qa-workflow.repair_reasons.provider_unavailable', [], 'en'));
        $this->assertNotSame('qa-workflow.repair_reasons.provider_unavailable', __('qa-workflow.repair_reasons.provider_unavailable', [], 'id'));
    }

    public function test_check_and_fix_clamps_extended_browser_review_deadline_within_run_budget(): void
    {
        config([
            'autoqa.local_targets' => ['http://127.0.0.1:9000'],
            'autoqa.browser_review_extended_timeout' => 3600,
        ]);
        $owner = User::factory()->create(['model_provider' => 'openai', 'model_name' => 'gpt-fixture', 'model_api_key' => 'fixture-key']);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'website_url' => 'http://127.0.0.1:9000',
            'repository_url' => self::REPOSITORY,
            'deployed_sha' => self::SHA,
        ]);
        $run = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'advanced' => true,
            'run_mode' => QaRun::CHECK_AND_FIX,
            'review_depth' => 'extended',
            'guidance' => 'Inspect dashboard.',
            'qa_sectors' => ['ux'],
        ]);

        $this->mock(TargetPolicy::class)->shouldReceive('assertAllowed')->once();
        $this->mock(GitHubAppClient::class, function ($mock): void {
            $mock->shouldReceive('listPullRequests')->andReturn(['items' => [], 'has_more' => false]);
            $mock->shouldReceive('inspectRepository')->andReturn(['default_branch' => 'main']);
            $mock->shouldReceive('repositoryTree')->andReturn([]);
        });

        $capturedDeadline = null;
        $this->mock(GuidedBrowserReview::class)->shouldReceive('review')->once()
            ->andReturnUsing(function ($r, $active, $progress, $srcRef, $obsRules, $model, $obsLink, ?float $deadline) use (&$capturedDeadline): array {
                $capturedDeadline = $deadline;

                return [
                    'scenarios' => [],
                    'source_sha' => self::SHA,
                    'observed' => true,
                    'checked_pages' => ['http://127.0.0.1:9000'],
                    'budget' => ['steps' => 1, 'limit' => 80, 'exhausted' => false, 'rules_considered' => 1],
                ];
            });

        app(QaAgent::class)->run($run->id);

        $this->assertIsFloat($capturedDeadline);
        $remainingBudget = $capturedDeadline - microtime(true);
        // Check & fix clamps browser deadline to <= 40% of (3600 - 180) = 1368s (never 3600s).
        $this->assertLessThanOrEqual(1400.0, $remainingBudget);
        $this->assertGreaterThan(60.0, $remainingBudget);
    }
}
