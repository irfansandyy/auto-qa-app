<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\QaAgent;
use App\Services\RepairSandbox;
use App\Services\RepositoryReview;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class GuidedBrowserReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guided_qa_signs_in_and_continues_through_multiple_observed_failures_without_sending_credentials_to_model(): void
    {
        $target = 'https://demo.example.test';
        $project = Project::factory()->create(['website_url' => $target.'/register']);
        $credentials = ['email' => 'guided-operator@example.test', 'password' => 'temporary-secret-93!',
            'fields' => [['label' => 'Workspace', 'value' => 'fixture-hidden-workspace']]];
        $run = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'advanced' => true,
            'guidance' => "Email {$credentials['email']}\nPassword {$credentials['password']}\nCheck search, due-date sorting, completion, and the mobile layout.",
            'qa_sectors' => ['ui', 'ux', 'backend'],
            'target_credentials' => $credentials,
            'allow_test_writes' => true,
        ]);
        $loginUrl = $target.'/login';
        $form = ['url' => $loginUrl, 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'email', 'label' => 'Email'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
            ['id' => 'e1-3', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
            ['id' => 'e1-4', 'tag' => 'input', 'type' => 'text', 'label' => 'Workspace'],
        ]];
        $dashboard = [
            'url' => $target.'/dashboard', 'source_sha' => str_repeat('a', 40), 'document_status' => 200,
            'text' => "Sign out Tasks Welcome January 2027 December 2026 Account {$credentials['email']} fixture-hidden-workspace ".rawurlencode($credentials['password']),
            'elements' => [['id' => 'e2-1', 'tag' => 'input', 'type' => 'search', 'label' => 'Search tasks']],
        ];
        $uppercaseSearch = [...$dashboard, 'elements' => [['id' => 'e9-1', 'tag' => 'input', 'type' => 'search', 'label' => 'Search tasks']]];
        $lowercaseSearch = [...$dashboard, 'text' => 'Sign out Tasks No results January 2027 December 2026 Progress 0 of 2',
            'elements' => [['id' => 'e3-1', 'tag' => 'button', 'type' => 'submit', 'label' => 'Complete task']]];
        $staleProgress = [...$lowercaseSearch, 'text' => 'Sign out Tasks Task complete January 2027 December 2026 Progress 0 of 2'];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->with($project->website_url, $project->target_mode, true)->andReturn([
            'session_id' => 'guidance-session',
            'snapshot' => ['url' => $project->website_url, 'elements' => [['id' => 'e0-1', 'tag' => 'a', 'label' => 'Sign in']]],
        ]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'click', 'id' => 'e0-1'])->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', [
            'tool' => 'fill', 'id' => 'e1-1', 'value' => $credentials['email'], 'sensitive' => true,
        ])->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', [
            'tool' => 'fill', 'id' => 'e1-2', 'value' => $credentials['password'], 'sensitive' => true,
        ])->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', [
            'tool' => 'fill', 'id' => 'e1-4', 'value' => 'fixture-hidden-workspace', 'sensitive' => true,
        ])->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'click', 'id' => 'e1-3'])->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'Welcome'])->andReturn(['snapshot' => $uppercaseSearch]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'fill', 'id' => 'e9-1', 'value' => 'welcome'])->andReturn(['snapshot' => $lowercaseSearch]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'click', 'id' => 'e3-1'])->andReturn(['snapshot' => $staleProgress]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'assert_layout'])->andReturn([
            'snapshot' => $staleProgress,
            'assertion' => ['width' => 375, 'horizontal_overflow_px' => 110, 'passed' => false],
        ]);
        $browser->shouldReceive('close')->once()->with('guidance-session')->andReturn([]);

        $plan = [
            ['title' => 'Search case variants', 'sector' => 'ux', 'expected' => 'The same task appears for both case variants.'],
            ['title' => 'Order due dates', 'sector' => 'backend', 'expected' => 'December 2026 appears before January 2027.'],
            ['title' => 'Update progress', 'sector' => 'ux', 'expected' => 'Progress follows the completed task immediately.'],
            ['title' => 'Fit mobile controls', 'sector' => 'ui', 'expected' => 'The dashboard fits a 375 px viewport.'],
        ];
        $decisions = [
            ['scenarios' => $plan],
            ['actions' => [
                ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'Welcome'],
                ['tool' => 'remember', 'checkpoint' => 'uppercase'],
                ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'welcome'],
                ['tool' => 'assert_result', 'check' => 'same_match', 'text' => 'Welcome', 'checkpoint' => 'uppercase'],
            ]],
            ['tool' => 'finish_scenario'],
            ['actions' => [
                ['tool' => 'assert_result', 'check' => 'ordered', 'text' => 'December 2026', 'other' => 'January 2027'],
                ['tool' => 'finish_scenario'],
            ]],
            ['actions' => [
                ['tool' => 'remember', 'checkpoint' => 'progress'],
                ['tool' => 'click', 'id' => 'e3-1'],
                ['tool' => 'assert_result', 'check' => 'replaced', 'text' => 'Progress 0 of 2', 'other' => 'Progress 1 of 2', 'checkpoint' => 'progress'],
                ['tool' => 'finish_scenario'],
            ]],
            ['actions' => [['tool' => 'assert_layout'], ['tool' => 'finish_scenario']]],
        ];
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->withArgs(fn ($user): bool => $user->is($project->user))->andReturnSelf();
        $model->shouldReceive('decide')->times(count($decisions))->andReturnUsing(function (string $instruction, array $context) use (&$decisions, $credentials): array {
            $request = json_encode([$instruction, $context], JSON_THROW_ON_ERROR);
            foreach ([$credentials['email'], $credentials['password'], 'fixture-hidden-workspace'] as $secret) {
                $this->assertStringNotContainsString($secret, $request);
                $this->assertStringNotContainsString(rawurlencode($secret), $request);
            }

            return array_shift($decisions);
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null);

        $this->assertSame(['passed', 'failed', 'failed', 'failed', 'failed'], array_column($result['scenarios'], 'status'));
        $this->assertStringContainsString('absent from the second', $result['scenarios'][1]['observed']);
        $this->assertStringContainsString('January 2027', $result['scenarios'][2]['observed']);
        $this->assertStringContainsString('still displayed', $result['scenarios'][3]['observed']);
        $this->assertStringContainsString('110 px', $result['scenarios'][4]['observed']);
        $this->assertSame(str_repeat('a', 40), $result['source_sha']);
        $this->assertSame(13, $result['budget']['steps']);
        $this->assertSame(6, $result['budget']['model_decisions']);
        $this->assertFalse($result['budget']['exhausted']);
    }

    public function test_model_planning_failure_falls_back_to_real_browser_checks_with_bounded_source_and_memory(): void
    {
        $project = Project::factory()->publishing()->create(['website_url' => 'https://demo.example.test/dashboard']);
        $sha = $project->deployed_sha;
        config(['repository-access.grants' => [$project->user_id => ['example/laravel-demo']]]);
        QaRun::factory()->for($project)->create(['automatic' => true, 'finished_at' => now(),
            'report' => ['guided_scenarios' => [['title' => 'Previous layout check', 'sector' => 'ui',
                'status' => 'failed', 'observed' => str_repeat('history', 1000)]]]]);
        $run = QaRun::factory()->for($project)->create(['qa_sectors' => ['ui', 'backend'], 'review_depth' => 'extended']);
        $path = 'public/dashboard.js';
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('repositoryTree')->once()->with($project->repository_url, $sha)
            ->andReturn([['path' => '.env', 'size' => 40], ['path' => $path, 'size' => 4000]]);
        $github->shouldReceive('readFiles')->once()->with($project->repository_url, $sha, [$path])
            ->andReturn([$path => str_repeat('sample source', 310)]);
        $page = ['url' => $project->website_url, 'title' => 'Dashboard', 'source_sha' => $sha,
            'text' => '12/9/2026 12/10/2026 12/2/2026 12/21/2026 1/4/2027',
            'elements' => [['id' => 'sort', 'tag' => 'button', 'type' => 'button', 'label' => 'Sort by due date']]];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'fallback', 'snapshot' => $page]);
        $browser->shouldReceive('act')->once()->ordered()->with('fallback', ['tool' => 'assert_page'])
            ->andReturn(['snapshot' => $page, 'assertion' => ['passed' => true]]);
        $browser->shouldReceive('act')->once()->ordered()->with('fallback', ['tool' => 'assert_layout'])
            ->andReturn(['snapshot' => $page, 'assertion' => ['passed' => false, 'width' => 375, 'horizontal_overflow_px' => 500]]);
        $browser->shouldReceive('act')->once()->ordered()->with('fallback', ['tool' => 'click', 'id' => 'sort'])
            ->andReturn(['snapshot' => [...$page, 'text' => '1/4/2027 12/10/2026 12/2/2026 12/21/2026 12/9/2026']]);
        $browser->shouldReceive('close')->once()->with('fallback')->andReturn([]);
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('decide')->once()->ordered()->andReturnUsing(function (string $instruction, array $context) use ($path): array {
            $this->assertSame([$path], $context['source']['paths']);
            $this->assertSame(1800, strlen($context['source']['excerpts'][$path]));
            $this->assertSame([['title' => 'Previous layout check', 'state' => 'failed', 'sector' => 'ui']], $context['project_memory']);

            return ['scenarios' => []];
        });
        $model->shouldReceive('decide')->once()->ordered()->andReturnUsing(function (string $instruction, array $context): array {
            $this->assertArrayNotHasKey('source', $context);

            return ['scenarios' => []];
        });

        $result = app(GuidedBrowserReview::class)->review($run, fn () => null, fn () => null,
            fn (?string $observed): array => ['sha' => $observed, 'origin' => 'observed']);

        $this->assertSame(['passed', 'failed', 'failed', 'not_tested'], array_column($result['scenarios'], 'status'));
        $this->assertSame(3, $result['budget']['steps']);
        $this->assertSame('no_executable_scenarios', $result['budget']['planning']);
        $this->assertSame([$path], $result['budget']['source_files_read']);
    }

    public function test_check_and_fix_saves_a_browser_proven_mobile_patch_without_a_model_or_repository_write(): void
    {
        config(['autoqa.local_targets' => ['http://127.0.0.1:8080']]);
        $project = Project::factory()->publishing()->local()->create();
        config(['repository-access.grants' => [$project->user_id => ['example/laravel-demo']]]);
        $run = QaRun::factory()->for($project)->create(['automatic' => true, 'advanced' => true,
            'run_mode' => QaRun::CHECK_AND_FIX, 'review_depth' => 'extended', 'qa_sectors' => ['ui', 'backend']]);
        $snapshot = ['url' => $project->website_url, 'document_status' => 200, 'source_sha' => $project->deployed_sha, 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('start')->once()->andReturn(['session_id' => 'public', 'snapshot' => $snapshot]);
        $browser->shouldReceive('act')->once()->with('public', ['tool' => 'assert_page'])->andReturn(['snapshot' => $snapshot, 'assertion' => ['passed' => true]]);
        $browser->shouldReceive('act')->once()->with('public', ['tool' => 'inspect_qa', 'sectors' => ['ui']])->andReturn(['snapshot' => $snapshot]);
        $browser->shouldReceive('close')->once()->andReturn([]);
        $path = 'public/dashboard.css';
        $stylesheet = '@media (max-width: 760px) { /* fixed tracks */ .task-list { grid-template-columns: 210px 690px; width: max-content; } }';
        $this->mock(GuidedBrowserReview::class)->shouldReceive('review')->once()->andReturn([
            'scenarios' => [['title' => 'Mobile layout', 'status' => 'failed', 'sector' => 'ui', 'expected' => 'Fits the viewport', 'observed' => '555 px overflow',
                'responsive_repair' => ['path' => $path, 'selector' => '.task-list', 'property' => 'grid-template-columns', 'original' => '210px 690px', 'after' => 0, 'wrap' => true]]],
            'source_sha' => $project->deployed_sha, 'budget' => [], 'diagnostics' => [['event' => 'model_planning_failed', 'attempt' => 1]],
        ]);
        $this->mock(RepositoryReview::class)->shouldReceive('review')->once()->andReturn(['findings' => [], 'coverage' => []]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readFiles')->once()->with($project->repository_url, $project->deployed_sha, [$path])->andReturn([$path => $stylesheet]);
        $github->shouldNotReceive('commitRepair');
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('ready')->once()->andReturn(false);
        $model->shouldNotReceive('decide');

        app(QaAgent::class)->run($run->id);

        $run->refresh();
        $this->assertSame('suggestion_ready', $run->status, $run->error ?? '');
        $this->assertStringContainsString("@media (max-width: 600px) {\n    .task-list {\n        grid-template-columns: minmax(0, 1fr);", $run->patch_files[$path]);
        $this->assertStringContainsString('.task-list table { table-layout: fixed; max-width: 100%; }', $run->patch_files[$path]);
        $this->assertSame('browser_measured_proposal', $run->report['repair_outcome']['code']);
        $this->actingAs($project->user)->get(route('runs.guided-trace', $run))->assertOk()->assertJsonPath('events.0.event', 'model_planning_failed');
        $this->actingAs(User::factory()->create())->get(route('runs.guided-trace', $run))->assertNotFound();
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function test_check_and_fix_prepares_a_reviewable_source_proposal_for_a_reproduced_guided_failure(bool $incompleteResponse, bool $expandedContext): void
    {
        config(['autoqa.local_targets' => ['http://127.0.0.1:8080']]);
        $project = Project::factory()->publishing()->local()->create();
        if ($expandedContext) {
            $project->user->update(['model_provider' => 'server_gemini']);
        }
        config(['repository-access.grants' => [$project->user_id => ['example/laravel-demo']]]);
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
        $snapshot = ['url' => $project->website_url, 'document_status' => 200, 'source_sha' => $sha, 'elements' => []];
        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('start')->once()->with($project->website_url, 'local', true)
            ->andReturn(['session_id' => 'public-sample', 'snapshot' => $snapshot]);
        $browser->shouldReceive('act')->once()->with('public-sample', ['tool' => 'assert_page'])
            ->andReturn(['assertion' => ['passed' => true], 'snapshot' => $snapshot]);
        $browser->shouldReceive('close')->once()->with('public-sample')->andReturn([]);
        $scenario = ['title' => 'Order due dates', 'status' => 'failed', 'sector' => 'backend',
            'expected' => 'December 2026 appears before January 2027.', 'observed' => 'January 2027 appeared before December 2026.'];
        $this->mock(GuidedBrowserReview::class)->shouldReceive('review')->once()->andReturn([
            'scenarios' => [$scenario], 'source_sha' => $sha,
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
        $model->shouldReceive('decide')->once()->ordered()->andReturnUsing(function (string $instruction, array $input) use ($scenario, $patch, $testPath, $sourcePath, $sourceFiles): array {
            $this->assertSame($scenario['expected'], $input['expected_behavior']);
            $this->assertSame($scenario['observed'], $input['failure']['observed']);
            $this->assertSame($sourceFiles, $input['source']);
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
}
