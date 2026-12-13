<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\QaAgent;
use App\Services\RepairSandbox;
use App\Services\RepositoryAccess;
use App\Services\RepositoryReview;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class GuidedBrowserReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_native_loop_keeps_credentials_out_of_model_context_and_records_the_models_report(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/login']);
        $credentials = ['email' => 'qa@example.test', 'password' => 'fixture-secret-93!'];
        $run = QaRun::factory()->for($project)->create([
            'guidance' => 'Inspect the dashboard for '.$credentials['email'],
            'qa_sectors' => ['ui', 'ux'],
            'target_credentials' => $credentials,
        ]);
        $form = ['url' => $project->website_url, 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'email', 'label' => 'Email'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
            ['id' => 'e1-3', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
        ]];
        $sha = str_repeat('a', 40);
        $dashboard = ['url' => 'https://demo.example.test/dashboard', 'source_sha' => $sha,
            'document_status' => 200, 'text' => 'Welcome, '.$credentials['email'], 'elements' => []];
        $preview = 'browser-guided-preview-1.png';
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided', 'snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-1', 'value' => $credentials['email'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-2', 'value' => $credentials['password'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'click', 'id' => 'e1-3'])
            ->andReturn(['snapshot' => $dashboard, 'accessibility' => 'heading '.$credentials['email']]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'inspect_page'])->andReturn([
            'snapshot' => $dashboard, 'accessibility' => '- heading "Tasks"',
            'images' => [['label' => '375 × 812', 'data' => 'aW1hZ2U=']],
            'passive_errors' => [['event' => 'script_error', 'message' => 'Preview component did not initialize.']],
            'preview_artifact' => $preview,
        ]);
        $browser->shouldReceive('guidedEvents')->twice()->with('guided')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided')->andReturn(['artifacts' => [['type' => 'preview', 'filename' => $preview]]]);

        $report = ['title' => 'Preview shows content outside its panel', 'severity' => 'high', 'category' => 'ui',
            'reproduction_steps' => ['Open the dashboard.', 'Inspect the preview on mobile.'],
            'root_cause_analysis' => 'The preview ignores its panel width.',
            'suggested_code_fix' => 'Size the preview relative to its containing panel.'];
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history, array $tools) use ($credentials): array {
            $this->assertSame(['navigate', 'inspect_page', 'interact', 'report_bug', 'finish_qa'], array_column($tools, 'name'));
            $this->assertSame([], $history);
            foreach ($credentials as $secret) {
                $this->assertStringNotContainsString($secret, $initial);
            }

            return ['assistant' => 'signed-turn', 'calls' => [['name' => 'inspect_page', 'id' => 'inspect', 'arguments' => []]]];
        });
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history) use ($report): array {
            $this->assertSame('signed-turn', $history[0]['assistant']);
            $this->assertSame('aW1hZ2U=', $history[0]['results'][0]['output']['images'][0]['data']);
            $this->assertSame('script_error', $history[0]['results'][0]['output']['passive_errors'][0]['event']);

            return ['assistant' => 'report-turn', 'calls' => [
                ['name' => 'report_bug', 'arguments' => $report],
                ['name' => 'finish_qa', 'arguments' => ['summary' => 'Reviewed desktop and mobile previews.']],
            ]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);

        $this->assertSame(['passed', 'failed'], array_column($result['scenarios'], 'status'));
        $this->assertSame($report['root_cause_analysis'], $result['scenarios'][1]['root_cause_analysis']);
        $this->assertSame($report['suggested_code_fix'], $result['scenarios'][1]['suggested_code_fix']);
        $this->assertSame($preview, $result['scenarios'][1]['preview_artifact']);
        $this->assertSame($sha, $result['source_sha']);
        $this->assertSame('Reviewed desktop and mobile previews.', $result['summary']);
        $this->assertSame(3, $result['budget']['steps']);
    }

    public function test_username_only_account_is_signed_in_by_the_harness_and_kept_out_of_model_context(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/login']);
        $credentials = ['username' => 'fixture-operator', 'password' => 'fixture-secret-93!'];
        $run = QaRun::factory()->for($project)->create([
            'qa_sectors' => ['ui', 'ux'],
            'target_credentials' => $credentials,
        ]);
        $form = ['url' => $project->website_url, 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'text', 'name' => 'username', 'label' => 'Login'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
            ['id' => 'e1-3', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
        ]];
        $dashboard = ['url' => 'https://demo.example.test/dashboard', 'document_status' => 200, 'text' => 'Welcome', 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-username', 'snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-username', ['tool' => 'fill', 'id' => 'e1-1', 'value' => $credentials['username'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-username', ['tool' => 'fill', 'id' => 'e1-2', 'value' => $credentials['password'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-username', ['tool' => 'click', 'id' => 'e1-3'])
            ->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-username', ['tool' => 'inspect_page'])
            ->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('guidedEvents')->once()->with('guided-username')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-username')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturnUsing(function (string $system, string $initial) use ($credentials): array {
            $this->assertStringNotContainsString($credentials['username'], $initial);
            $this->assertStringNotContainsString($credentials['password'], $initial);
            $this->assertStringContainsString('"configured_fields":["username","password"]', $initial);

            return ['assistant' => 'username-turn', 'calls' => [
                ['id' => 'u1', 'name' => 'inspect_page', 'arguments' => []],
                ['id' => 'u2', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Signed in with the username account.']],
            ]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);

        $this->assertSame('Sign in with the test account', $result['scenarios'][0]['title']);
        $this->assertSame('passed', $result['scenarios'][0]['status']);
        $this->assertSame('Signed in with the username account.', $result['summary']);
    }

    public function test_model_failure_keeps_partial_evidence_and_closes_the_browser(): void
    {
        $run = QaRun::factory()->create(['qa_sectors' => ['ui']]);
        $page = ['url' => $run->project->website_url, 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided', 'snapshot' => $page]);
        $browser->shouldReceive('act')->once()->with('guided', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $page]);
        $browser->shouldReceive('close')->once()->with('guided')->andReturn(['artifacts' => [['type' => 'preview', 'filename' => 'browser-partial.png']]]);
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn(['assistant' => 'signed-turn', 'calls' => [['name' => 'inspect_page', 'arguments' => []]]]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andThrow(new \RuntimeException('Google refused the native tool request.', 400));
        $model->shouldReceive('switchToolFallback')->once()->andReturnFalse();

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);

        $this->assertSame(['not_tested'], array_column($result['scenarios'], 'status'));
        $this->assertTrue($result['observed']);
        $this->assertSame('tool_review_interrupted', $result['diagnostics'][0]['event']);
        $this->assertSame('browser-partial.png', $result['artifacts'][0]['filename']);
    }

    public function test_action_budget_limits_the_number_of_dispatched_calls_in_a_batch(): void
    {
        config(['autoqa.max_steps' => 1]);
        $run = QaRun::factory()->create(['review_depth' => 'standard']);
        $page = ['url' => $run->project->website_url, 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided', 'snapshot' => $page]);
        $browser->shouldReceive('act')->once()->with('guided', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $page]);
        $browser->shouldReceive('close')->once()->with('guided')->andReturn([]);
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturn(['assistant' => 'signed-turn', 'calls' => [
            ['name' => 'inspect_page', 'arguments' => []],
            ['name' => 'interact', 'arguments' => ['action' => 'click', 'role_or_selector' => 'e1-1']],
        ]]);

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);

        $this->assertSame(1, $result['budget']['steps']);
        $this->assertTrue($result['budget']['exhausted']);
    }

    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function test_check_and_fix_prepares_a_reviewable_source_proposal_for_a_reproduced_guided_failure(bool $incompleteResponse, bool $expandedContext): void
    {
        config(['autoqa.local_targets' => ['http://127.0.0.1:8080']]);
        $project = Project::factory()->publishing()->local()->create();
        if ($expandedContext) {
            $project->user->update(['model_provider' => 'server_gemini']);
        }
        app(RepositoryAccess::class)->grant($project->user, 'example/laravel-demo');
        $run = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'advanced' => true,
            'run_mode' => QaRun::CHECK_AND_FIX,
            'review_depth' => 'standard',
            'guidance' => 'Check whether due dates sort chronologically.',
            'qa_sectors' => ['backend'],
            'target_credentials' => ['email' => 'proposal-user@example.test', 'password' => 'proposal-temporary-password!'],
        ]);
        $sha = $project->deployed_sha;
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldNotReceive('start');
        $scenario = ['title' => 'Order due dates', 'status' => 'failed', 'sector' => 'backend',
            'expected' => 'December 2026 appears before January 2027.', 'observed' => 'January 2027 appeared before December 2026.'];
        $this->mock(GuidedBrowserReview::class)->shouldReceive('review')->once()->andReturn([
            'scenarios' => [$scenario], 'source_sha' => $sha, 'observed' => true,
            'budget' => ['steps' => 4, 'limit' => 36, 'exhausted' => false, 'rules_considered' => 2],
        ]);
        $this->mock(RepositoryReview::class)->shouldReceive('review')->once()->andReturn([
            'findings' => [], 'coverage' => ['source_status' => 'reviewed'],
        ]);
        $sourcePath = 'app/Http/Controllers/TaskController.php';
        $testPath = 'tests/Feature/TaskSortRegressionTest.php';
        $source = '<?php // Original task sort';
        $sourceFiles = [$sourcePath => $source];
        if ($expandedContext) {
            foreach (range(1, 5) as $index) {
                $sourceFiles['app/Support/DateHelper'.$index.'.php'] = str_repeat('Date fixture ', 1400);
            }
        }
        $patch = [$sourcePath => '<?php // Revised task sort', $testPath => '<?php // Synthetic dates regression'];
        $tree = [['path' => '.env', 'size' => 12]];
        foreach ($sourceFiles as $path => $content) {
            $tree[] = ['path' => $path, 'size' => strlen($content)];
        }
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('listPullRequests')->once()->andReturn(['items' => [], 'has_more' => false]);
        $github->shouldReceive('inspectRepository')->once()->with($project->repository_url)->andReturn(['default_branch' => 'main']);
        $github->shouldReceive('repositoryTree')->once()->with($project->repository_url, $sha)
            ->andReturn($tree);
        $github->shouldReceive('readFiles')->once()->with($project->repository_url, $sha, array_keys($sourceFiles))->andReturn($sourceFiles);
        $github->shouldNotReceive('commitRepair');
        $github->shouldNotReceive('createDraftPullRequest');
        $sandbox = $this->mock(RepairSandbox::class);
        $sandbox->shouldReceive('ready')->once()->andReturn(true);
        $sandbox->shouldReceive('verify')->once()->withArgs(fn (QaRun $verified, array $files, string $test, array $actions): bool => $verified->is($run) && $files === $patch && $test === $testPath && $actions === [])
            ->andReturn(['regression_passed' => true, 'passed' => false]);
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('ready')->once()->andReturn(true);
        if ($incompleteResponse) {
            $model->shouldReceive('decide')->once()->ordered()->andThrow(new \RuntimeException('The model response was incomplete.'));
        }
        $model->shouldReceive('decide')->once()->ordered()->andReturnUsing(function (string $instruction, array $input) use ($scenario, $patch, $testPath, $sourcePath, $sourceFiles, $incompleteResponse): array {
            $this->assertSame($scenario['expected'], $input['expected_behavior']);
            $this->assertSame($scenario['observed'], $input['failure']['observed']);
            $this->assertSame($incompleteResponse ? array_slice($sourceFiles, 0, 2, preserve_keys: true) : $sourceFiles, $input['source']);
            $this->assertStringNotContainsString('proposal-temporary-password!', json_encode($input, JSON_THROW_ON_ERROR));

            return ['diagnosis' => 'The dates were compared as display strings.',
                'edits' => [['path' => $sourcePath, 'before' => 'Original task sort', 'after' => 'Revised task sort']],
                'regression_test' => $testPath, 'regression_source' => $patch[$testPath]];
        });

        app(QaAgent::class)->run($run->id);

        $run->refresh();
        $this->assertSame('suggestion_ready', $run->status, $run->error ?? '');
        $this->assertSame('guided_regression_passed', $run->report['repair_outcome']['code']);
        $this->assertSame($patch, $run->patch_files);
        $this->assertSame($scenario['title'], $run->findings()->sole()->title);
        $this->assertNull($run->target_credentials);
        $this->assertNull($run->pr_url);
    }

    public function test_tools_schemas_and_authentication_context_document_limits_and_password_policy(): void
    {
        $tools = collect(GuidedBrowserReview::tools())->keyBy('name');
        $this->assertStringContainsString('EXACT element id', $tools['interact']['parameters']['properties']->role_or_selector['description']);
        $this->assertStringContainsString('NEVER call fill on input[type=password]', $tools['interact']['parameters']['properties']->value['description']);
        $this->assertStringContainsString('Enter, Tab, Escape, Space, ArrowDown, or ArrowUp', $tools['interact']['parameters']['properties']->value['description']);
        $this->assertStringContainsString('1024', $tools['navigate']['parameters']['properties']->url['description']);
        $this->assertStringContainsString('1..180', $tools['report_bug']['parameters']['properties']->title['description']);
        $this->assertStringContainsString('1..10', $tools['report_bug']['parameters']['properties']->reproduction_steps['description']);
        $this->assertStringContainsString('1..1600', $tools['finish_qa']['parameters']['properties']->summary['description']);

        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/login']);
        $credentials = [
            'email' => 'qa@example.test',
            'password' => 'super-secret-pass-42!',
            'fields' => [['label' => 'Workspace', 'type' => 'text', 'value' => 'acme-secret-ws']],
        ];
        $run = QaRun::factory()->for($project)->create([
            'qa_sectors' => ['ux'],
            'target_credentials' => $credentials,
        ]);
        $form = ['url' => $project->website_url, 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'text', 'label' => 'Account', 'autocomplete' => 'username', 'name' => 'user_login'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password', 'name' => 'password'],
            ['id' => 'e1-3', 'tag' => 'input', 'type' => 'text', 'label' => '', 'placeholder' => 'Workspace', 'name' => 'workspace_slug'],
            ['id' => 'e1-4', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
        ]];
        $dashboard = ['url' => 'https://demo.example.test/home', 'document_status' => 200, 'text' => 'Dashboard', 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided', 'snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-1', 'value' => 'qa@example.test', 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-2', 'value' => 'super-secret-pass-42!', 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-3', 'value' => 'acme-secret-ws', 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'click', 'id' => 'e1-4'])
            ->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('guidedEvents')->once()->with('guided')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturnUsing(function (string $system, string $initial): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($decoded['authentication']['pre_authenticated']);
            $this->assertTrue($decoded['authentication']['signed_in_by_harness']);
            $this->assertSame(['email', 'password', 'Workspace'], $decoded['authentication']['configured_fields']);
            $this->assertStringContainsString('input[type="password"]', $decoded['authentication']['password_field_policy']);
            $this->assertStringNotContainsString('super-secret-pass-42!', $initial);
            $this->assertStringNotContainsString('acme-secret-ws', $initial);
            $this->assertStringContainsString('pre_authenticated', $system);

            return ['assistant' => 'a1', 'calls' => [['name' => 'finish_qa', 'arguments' => ['summary' => 'Verified pre-authenticated session.']]]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $this->assertSame('Verified pre-authenticated session.', $result['summary']);
    }

    public function test_select_validation_synthetic_input_pinpoint_errors_and_fallback_lessons(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/form']);
        $run = QaRun::factory()->for($project)->create(['qa_sectors' => ['ux']]);
        $page = [
            'url' => 'https://demo.example.test/form',
            'document_status' => 200,
            'text' => 'Task Form',
            'elements' => [
                ['id' => 'e1-1', 'tag' => 'input', 'type' => 'text', 'label' => 'Filter'],
                ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
                ['id' => 'e1-3', 'tag' => 'select', 'label' => 'Quarter', 'options' => [
                    ['value' => 'q1', 'text' => 'Q1: 2026/01 & 2026/02'],
                    ['value' => 'q2', 'text' => 'Q2: 2026/03 & 2026/04'],
                ]],
                ['id' => 'e1-4', 'tag' => 'a', 'role' => 'link', 'label' => 'Tasks', 'text' => 'Tasks', 'read_only_url' => 'https://demo.example.test/tasks'],
            ],
        ];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided', 'snapshot' => $page]);
        // Only valid calls should reach BrowserWorker::act!
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'navigate', 'url' => 'https://demo.example.test/hidden'])
            ->andThrow(new \RuntimeException('Guided QA can only follow a visible link or revisit a page it opened earlier.'));
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'fill', 'id' => 'e1-1', 'value' => 'due:2026/12/31 status=open! #1 50%? a&b;'])
            ->andReturn(['snapshot' => $page]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided', ['tool' => 'select', 'id' => 'e1-3', 'value' => 'Q1: 2026/01 & 2026/02'])
            ->andReturn(['snapshot' => $page]);
        $browser->shouldReceive('guidedEvents')->times(9)->with('guided')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 't1',
            'calls' => [
                ['id' => 'c1', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => '#filter-input', 'value' => 'x']],
                ['id' => 'c2', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-99', 'value' => 'x']],
                ['id' => 'c3', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-2', 'value' => 'abc']],
                ['id' => 'c4', 'name' => 'interact', 'arguments' => ['action' => 'press', 'role_or_selector' => 'e1-1', 'value' => 'ArrowRight']],
                ['id' => 'c5', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-3', 'value' => 'Q9: Unknown']],
                ['id' => 'c6', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-1', 'value' => '<script>alert(1)</script>']],
                ['id' => 'c7', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-1', 'value' => 'javascript:alert(1)']],
                ['id' => 'c8', 'name' => 'navigate', 'arguments' => ['url' => 'https://demo.example.test/hidden']],
                ['id' => 'c9', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-1', 'value' => 'due:2026/12/31 status=open! #1 50%? a&b;']],
                ['id' => 'c10', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-3', 'value' => ' Q1: 2026/01 & 2026/02 ']],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history): array {
            $results = array_column($history[0]['results'], 'output', 'id');
            $this->assertSame('invalid_element_selector', $results['c1']['code']);
            $this->assertSame('role_or_selector', $results['c1']['field']);
            $this->assertSame('#filter-input', $results['c1']['actual']);
            $this->assertNotEmpty($results['c1']['corrective_hint']);

            $this->assertSame('stale_element_ref', $results['c2']['code']);
            $this->assertSame('password_field_blocked', $results['c3']['code']);
            $this->assertSame('invalid_press_key', $results['c4']['code']);
            $this->assertSame(['Enter', 'Tab', 'Escape', 'Space', 'ArrowDown', 'ArrowUp'], $results['c4']['limit_or_allowed']);

            $this->assertSame('invalid_select_option', $results['c5']['code']);
            $this->assertSame(['Q1: 2026/01 & 2026/02', 'Q2: 2026/03 & 2026/04'], $results['c5']['limit_or_allowed']);

            $this->assertSame('invalid_synthetic_input', $results['c6']['code']);
            $this->assertSame('invalid_synthetic_input', $results['c7']['code']);
            $this->assertSame('unvisited_navigate_url', $results['c8']['code']);
            $this->assertArrayNotHasKey('error', $results['c9']);
            $this->assertArrayNotHasKey('error', $results['c10']);

            throw new \RuntimeException('Rate limited mid-session', 429);
        });
        $model->shouldReceive('switchToolFallback')->once()->andReturnTrue();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(5, $decoded['recent_tool_error_lessons']);
            $this->assertSame(['invalid_press_key', 'invalid_select_option', 'invalid_synthetic_input', 'invalid_synthetic_input', 'unvisited_navigate_url'], array_column($decoded['recent_tool_error_lessons'], 'code'));

            return ['assistant' => 't3', 'calls' => [['name' => 'finish_qa', 'arguments' => ['summary' => 'Recovered and completed review.']]]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $this->assertSame('Recovered and completed review.', $result['summary']);
    }

    public function test_fallback_preserves_rich_session_handoff_without_ephemeral_ids_and_merges_reported_findings(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/dashboard']);
        $run = QaRun::factory()->for($project)->create(['qa_sectors' => ['ui', 'ux']]);
        $dashboard = [
            'url' => 'https://demo.example.test/dashboard',
            'document_status' => 200,
            'text' => 'Dashboard',
            'elements' => [
                ['id' => 'e1-1', 'tag' => 'input', 'type' => 'search', 'label' => 'Search tasks'],
                ['id' => 'e1-2', 'tag' => 'a', 'role' => 'link', 'label' => 'Reports', 'text' => 'Reports', 'read_only_url' => 'https://demo.example.test/reports'],
            ],
        ];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-handoff', 'snapshot' => $dashboard, 'preview_artifact' => 'browser-handoff-1.png']);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-handoff', ['tool' => 'fill', 'id' => 'e1-1', 'value' => 'Alpha'])
            ->andReturn(['snapshot' => $dashboard, 'preview_artifact' => 'browser-handoff-1.png']);
        $browser->shouldReceive('guidedEvents')->twice()->with('guided-handoff')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-handoff')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 'turn-1',
            'calls' => [
                ['id' => 'c1', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e1-1', 'value' => 'Alpha']],
                ['id' => 'c2', 'name' => 'report_bug', 'arguments' => [
                    'title' => 'Search input ignores uppercase queries',
                    'severity' => 'medium',
                    'category' => 'functional',
                    'reproduction_steps' => ['Fill Search tasks with Alpha.'],
                    'root_cause_analysis' => 'Query filter compares lowercase strings only.',
                    'suggested_code_fix' => 'Normalize query case before filtering.',
                ]],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andThrow(new \RuntimeException('Daily quota exceeded', 429));
        $model->shouldReceive('switchToolFallback')->once()->andReturnTrue();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial): array {
            $this->assertStringContainsString('session_handoff', $system);
            $this->assertStringContainsString('transparent in guided screenshots for privacy', $system);

            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $handoff = $decoded['session_handoff'] ?? null;
            $this->assertIsArray($handoff);
            $this->assertTrue($handoff['resumed_after_fallback']);
            $this->assertSame(['https://demo.example.test/dashboard'], $handoff['visited_pages']);
            $this->assertSame(['https://demo.example.test/reports'], $handoff['unvisited_links']);
            $this->assertSame(1, $handoff['browser_actions_completed']);
            $this->assertCount(1, $handoff['completed_actions']);
            $this->assertSame('/dashboard', $handoff['completed_actions'][0]['url_path']);
            $this->assertSame('interact:fill', $handoff['completed_actions'][0]['tool']);
            $this->assertDoesNotMatchRegularExpression('/\be\d+-\d+\b/', json_encode($handoff['completed_actions'], JSON_THROW_ON_ERROR));
            $this->assertSame('Search input ignores uppercase queries', $handoff['already_reported_in_this_run'][0]['title']);

            $memoryTitles = array_column($decoded['project_memory']['already_diagnosed_this_commit'] ?? [], 'title');
            $this->assertContains('Search input ignores uppercase queries', $memoryTitles);

            return ['assistant' => 'turn-3', 'calls' => [['id' => 'c3', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Resumed cleanly from handoff.']]]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $this->assertSame('Resumed cleanly from handoff.', $result['summary']);
    }

    public function test_duplicate_report_bug_is_rejected_for_current_run_and_project_memory(): void
    {
        $sha = str_repeat('b', 40);
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/dashboard', 'deployed_sha' => $sha]);
        $project->qaMemories()->create([
            'commit_sha' => $sha,
            'kind' => 'defect',
            'scope_key' => 'defect:overflow',
            'title' => 'Mobile horizontal overflow on task table',
            'url' => 'https://demo.example.test/dashboard',
            'sector' => 'ui',
            'outcome' => 'diagnosed',
        ]);
        $run = QaRun::factory()->for($project)->create(['base_sha' => $sha, 'qa_sectors' => ['ui', 'ux']]);
        $dashboard = ['url' => 'https://demo.example.test/dashboard', 'source_sha' => $sha, 'document_status' => 200, 'elements' => []];

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-dup', 'snapshot' => $dashboard, 'preview_artifact' => 'browser-dup-1.png']);
        $browser->shouldReceive('act')->once()->with('guided-dup', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $dashboard, 'preview_artifact' => 'browser-dup-1.png']);
        $browser->shouldReceive('guidedEvents')->twice()->with('guided-dup')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-dup')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 't1',
            'calls' => [
                ['id' => 'a1', 'name' => 'inspect_page', 'arguments' => []],
                ['id' => 'a2', 'name' => 'report_bug', 'arguments' => [
                    'title' => 'Task search is case sensitive',
                    'severity' => 'medium',
                    'category' => 'functional',
                    'reproduction_steps' => ['Type uppercase query into search box.'],
                    'root_cause_analysis' => 'Filter does case-sensitive match.',
                    'suggested_code_fix' => 'Use case-insensitive comparison.',
                ]],
                ['id' => 'a3', 'name' => 'report_bug', 'arguments' => [
                    'title' => 'Case-sensitive task search fails on uppercase query',
                    'severity' => 'medium',
                    'category' => 'functional',
                    'reproduction_steps' => ['Type uppercase query into search box again.'],
                    'root_cause_analysis' => 'Filter does case-sensitive match.',
                    'suggested_code_fix' => 'Use case-insensitive comparison.',
                ]],
                ['id' => 'a4', 'name' => 'report_bug', 'arguments' => [
                    'title' => 'Horizontal overflow on mobile task table',
                    'severity' => 'medium',
                    'category' => 'ui',
                    'reproduction_steps' => ['Open dashboard at 375px.'],
                    'root_cause_analysis' => 'Table overflows horizontally.',
                    'suggested_code_fix' => 'Wrap table in scroll container.',
                ]],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history): array {
            $results = array_column($history[0]['results'], 'output', 'id');
            $this->assertTrue($results['a2']['recorded']);
            $this->assertFalse($results['a3']['recorded']);
            $this->assertTrue($results['a3']['duplicate']);
            $this->assertFalse($results['a4']['recorded']);
            $this->assertTrue($results['a4']['duplicate']);

            return ['assistant' => 't2', 'calls' => [['id' => 'a5', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Finished without duplicate findings.']]]];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $failed = array_values(array_filter($result['scenarios'], static fn (array $s): bool => $s['status'] === 'failed'));
        $this->assertCount(1, $failed);
        $this->assertSame('Task search is case sensitive', $failed[0]['title']);
    }

    public function test_semantic_action_loop_guard_detects_cross_epoch_repeats_and_auto_finishes_cleanly(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/dashboard']);
        $run = QaRun::factory()->for($project)->create(['qa_sectors' => ['ux']]);
        $snapEpoch1 = [
            'url' => 'https://demo.example.test/dashboard',
            'document_status' => 200,
            'elements' => [['id' => 'e7-2', 'tag' => 'input', 'type' => 'text', 'label' => 'Search']],
        ];
        $snapEpoch2 = [
            'url' => 'https://demo.example.test/dashboard',
            'document_status' => 200,
            'elements' => [['id' => 'e36-2', 'tag' => 'input', 'type' => 'text', 'label' => 'Search']],
        ];
        $snapEpoch3 = [
            'url' => 'https://demo.example.test/dashboard',
            'document_status' => 200,
            'elements' => [['id' => 'e48-2', 'tag' => 'input', 'type' => 'text', 'label' => 'Search']],
        ];

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-loop', 'snapshot' => $snapEpoch1]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-loop', ['tool' => 'fill', 'id' => 'e7-2', 'value' => 'milk'])->andReturn(['snapshot' => $snapEpoch2]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-loop', ['tool' => 'fill', 'id' => 'e36-2', 'value' => 'milk'])->andReturn(['snapshot' => $snapEpoch3]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-loop', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $snapEpoch3]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-loop', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $snapEpoch3]);
        $browser->shouldReceive('close')->once()->with('guided-loop')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 't1',
            'calls' => [
                ['id' => 'l1', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e7-2', 'value' => 'milk']],
                ['id' => 'l2', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e36-2', 'value' => 'milk']],
                // 3rd identical semantic fill across a new epoch e48-2 triggers warning #1 (without hitting browser->act!)
                ['id' => 'l3', 'name' => 'interact', 'arguments' => ['action' => 'fill', 'role_or_selector' => 'e48-2', 'value' => 'milk']],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history): array {
            $results = array_column($history[0]['results'], 'output', 'id');
            $this->assertTrue($results['l3']['loop_detected']);

            return [
                'assistant' => 't2',
                'calls' => [
                    ['id' => 'l4', 'name' => 'inspect_page', 'arguments' => []],
                    ['id' => 'l5', 'name' => 'inspect_page', 'arguments' => []],
                    // 3rd consecutive inspect_page on unchanged URL triggers warning #2
                    ['id' => 'l6', 'name' => 'inspect_page', 'arguments' => []],
                    // 4th attempt triggers warning #3 -> auto-finish cleanly
                    ['id' => 'l7', 'name' => 'inspect_page', 'arguments' => []],
                ],
            ];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $this->assertNotNull($result['summary']);
        $this->assertStringContainsString('loop guard', strtolower($result['summary']));
        $this->assertSame('loop_guard_finalized', $result['diagnostics'][0]['event']);
        $this->assertSame(4, $result['budget']['browser_actions']);
    }

    public function test_pre_authenticated_session_excludes_auth_routes_from_premature_finish_nudge(): void
    {
        config(['autoqa.browser_min_actions' => 10, 'autoqa.max_steps' => 40]);
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/login']);
        $run = QaRun::factory()->for($project)->create([
            'qa_sectors' => ['ux'],
            'target_credentials' => ['email' => 'qa@example.test', 'password' => 'secret-pass-1!'],
        ]);
        $loginForm = ['url' => 'https://demo.example.test/login', 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'email', 'label' => 'Email'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
            ['id' => 'e1-3', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
        ]];
        $dashboard = [
            'url' => 'https://demo.example.test/dashboard',
            'document_status' => 200,
            'text' => 'Welcome dashboard',
            'elements' => [
                ['id' => 'e2-1', 'tag' => 'a', 'label' => 'Login', 'text' => 'Login', 'read_only_url' => 'https://demo.example.test/login'],
                ['id' => 'e2-2', 'tag' => 'a', 'label' => 'Register', 'text' => 'Register', 'read_only_url' => 'https://demo.example.test/register'],
            ],
        ];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-auth', 'snapshot' => $loginForm]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-auth', ['tool' => 'fill', 'id' => 'e1-1', 'value' => 'qa@example.test', 'sensitive' => true])->andReturn(['snapshot' => $loginForm]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-auth', ['tool' => 'fill', 'id' => 'e1-2', 'value' => 'secret-pass-1!', 'sensitive' => true])->andReturn(['snapshot' => $loginForm]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-auth', ['tool' => 'click', 'id' => 'e1-3'])->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-auth', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('guidedEvents')->once()->with('guided-auth')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-auth')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturn([
            'assistant' => 'a1',
            'calls' => [
                ['id' => 'c1', 'name' => 'inspect_page', 'arguments' => []],
                ['id' => 'c2', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Covered all non-auth routes.']],
            ],
        ]);

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);
        $this->assertSame('Covered all non-auth routes.', $result['summary']);
    }
}
