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
use App\Services\RepositoryReview;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class GuidedBrowserReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guided_qa_signs_in_and_continues_through_multiple_observed_failures_without_sending_credentials_to_model(): void
    {
        $target = 'https://demo.example.test';
        $project = Project::factory()->create(['website_url' => $target.'/register']);
        $credentials = ['email' => 'guided-operator@example.test', 'password' => 'temporary-secret-93!'];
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
        ]];
        $dashboard = [
            'url' => $target.'/dashboard', 'source_sha' => str_repeat('a', 40), 'document_status' => 200,
            'text' => "Sign out Tasks Welcome January 2027 December 2026 Account {$credentials['email']} ".rawurlencode($credentials['password']),
            'elements' => [['id' => 'e2-1', 'tag' => 'input', 'type' => 'search', 'label' => 'Search tasks']],
        ];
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
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'click', 'id' => 'e1-3'])->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'Welcome'])->andReturn(['snapshot' => $dashboard]);
        $browser->shouldReceive('act')->once()->ordered()->with('guidance-session', ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'welcome'])->andReturn(['snapshot' => $lowercaseSearch]);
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
            ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'Welcome'],
            ['tool' => 'remember', 'checkpoint' => 'uppercase'],
            ['tool' => 'fill', 'id' => 'e2-1', 'value' => 'welcome'],
            ['tool' => 'assert_result', 'check' => 'same_match', 'text' => 'Welcome', 'checkpoint' => 'uppercase'],
            ['tool' => 'finish_scenario'],
            ['tool' => 'assert_result', 'check' => 'ordered', 'text' => 'December 2026', 'other' => 'January 2027'],
            ['tool' => 'finish_scenario'],
            ['tool' => 'remember', 'checkpoint' => 'progress'],
            ['tool' => 'click', 'id' => 'e3-1'],
            ['tool' => 'assert_result', 'check' => 'replaced', 'text' => 'Progress 0 of 2', 'other' => 'Progress 1 of 2', 'checkpoint' => 'progress'],
            ['tool' => 'finish_scenario'],
            ['tool' => 'assert_layout'],
            ['tool' => 'finish_scenario'],
        ];
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->withArgs(fn ($user): bool => $user->is($project->user))->andReturnSelf();
        $model->shouldReceive('decide')->times(count($decisions))->andReturnUsing(function (string $instruction, array $context) use (&$decisions, $credentials): array {
            $request = json_encode([$instruction, $context], JSON_THROW_ON_ERROR);
            foreach ($credentials as $secret) {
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

    public function test_check_and_fix_prepares_a_reviewable_source_proposal_for_a_reproduced_guided_failure(): void
    {
        config(['autoqa.local_targets' => ['http://127.0.0.1:8080']]);
        $project = Project::factory()->publishing()->local()->create();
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
        $patch = [$sourcePath => '<?php // Revised task sort', $testPath => '<?php // Synthetic dates regression'];
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('inspectRepository')->once()->with($project->repository_url)->andReturn(['default_branch' => 'main']);
        $github->shouldReceive('repositoryTree')->once()->with($project->repository_url, $sha)
            ->andReturn([['path' => $sourcePath, 'size' => strlen($source)]]);
        $github->shouldReceive('readFiles')->once()->with($project->repository_url, $sha, [$sourcePath])->andReturn([$sourcePath => $source]);
        $github->shouldNotReceive('commitRepair');
        $github->shouldNotReceive('createDraftPullRequest');
        $sandbox = $this->mock(RepairSandbox::class);
        $sandbox->shouldReceive('ready')->once()->andReturn(true);
        $sandbox->shouldReceive('verify')->once()->withArgs(fn (QaRun $verified, array $files, string $test, array $actions): bool => $verified->is($run) && $files === $patch && $test === $testPath && $actions === [])
            ->andReturn(['regression_passed' => true, 'passed' => false]);
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('ready')->once()->andReturn(true);
        $model->shouldReceive('decide')->once()->ordered()->andReturn(['files' => [$sourcePath]]);
        $model->shouldReceive('decide')->once()->ordered()->andReturnUsing(function (string $instruction, array $input) use ($scenario, $patch, $testPath): array {
            $this->assertSame($scenario['expected'], $input['expected_behavior']);
            $this->assertSame($scenario['observed'], $input['failure']['observed']);
            $this->assertStringNotContainsString('proposal-temporary-password!', json_encode($input, JSON_THROW_ON_ERROR));

            return ['diagnosis' => 'The dates were compared as display strings.', 'patch_files' => $patch, 'regression_test' => $testPath];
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
