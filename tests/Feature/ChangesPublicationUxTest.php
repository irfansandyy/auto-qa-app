<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\RepositoryWorkspace;
use App\Models\Finding;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\BrowserWorker;
use App\Services\FindingEvidenceEnricher;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\QaAgent;
use App\Services\RepositoryAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ChangesPublicationUxTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_changes_page_shows_accept_pr_and_pull_controls_for_suggestion_ready_and_honors_file_selection(): void
    {
        $this->withoutVite();
        Queue::fake();

        $owner = User::factory()->create();
        $sha = str_repeat('a', 40);
        $project = Project::factory()->for($owner)->local()->publishing()->create([
            'repository_url' => 'https://github.com/demo/trace-app',
            'deployed_sha' => $sha,
            'base_branch' => 'main',
        ]);
        app(RepositoryAccess::class)->grant($owner, 'demo/trace-app', write: true);

        $run = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECK_AND_FIX,
            'status' => 'suggestion_ready',
            'base_sha' => $sha,
            'patch_files' => [
                'composer.json' => '{"require":{"laravel/framework":"^12.0"}}',
                'app/Http/Middleware/SecurityHeaders.php' => "<?php\nnamespace App\\Http\\Middleware;\nclass SecurityHeaders {}\n",
            ],
            'verification' => [
                'status' => 'sandbox_passed',
                'sandbox_verified' => true,
                'message' => 'All 2 interactive sandbox check(s) passed.',
                'sandbox_checks' => [
                    ['command' => 'composer update laravel/framework --with-all-dependencies', 'ok' => true, 'exit_code' => 0, 'duration_ms' => 4200, 'mode' => 'local', 'summary' => 'Upgraded laravel/framework'],
                    ['command' => 'php artisan test', 'ok' => true, 'exit_code' => 0, 'duration_ms' => 1100, 'mode' => 'local', 'summary' => 'Tests: 14 passed'],
                ],
            ],
            'report' => [
                'patch_repository' => $project->repository_url,
                'base_branch' => 'main',
                'diagnosis' => 'Upgraded Laravel and added SecurityHeaders middleware.',
            ],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readWorkspaceFile')->andReturn(['content' => '{"require":{"laravel/framework":"^11.10"}}']);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes',
            'projectId' => $project->id,
            'runId' => $run->id,
        ])
            ->assertSee(__('run-results.accept_create_pr'))
            ->assertSee(__('run-results.accept_pull_to_repo'))
            ->assertSee(__('run-results.create_draft'))
            ->assertSee('composer update laravel/framework --with-all-dependencies')
            ->assertSee('Tests: 14 passed')
            ->set('selectedChangeFiles', ['composer.json'])
            ->call('publishReviewedRepair', true, false)
            ->assertHasNoErrors();

        $run->refresh();
        $this->assertSame('publication_queued', $run->status);
        $this->assertSame('auto_merge', $run->publication_mode);
        $this->assertSame(['composer.json'], $run->report['selected_publish_files']);
        Queue::assertPushed(ExecuteQaRun::class);

        // Execute queued publication: enableRepairAutoMerge reports disabled -> falls back cleanly to ready + direct mergePullRequest!
        $commitSha = str_repeat('c', 40);
        $expectedSubset = ['composer.json' => '{"require":{"laravel/framework":"^12.0"}}'];
        $expectedBranch = 'agent/fix-'.$run->id.'-'.substr(hash('sha256', json_encode($expectedSubset)), 0, 8);

        $github->shouldReceive('assertPublicationAllowed')->once()->with($project->repository_url, 'main', $sha);
        $github->shouldReceive('commitRepair')->once()->with($project->repository_url, $sha, $expectedBranch, $expectedSubset, 'Repair QA finding #'.$run->id)
            ->andReturn(['branch' => $expectedBranch, 'sha' => $commitSha]);
        $github->shouldReceive('createDraftPullRequest')->once()->andReturn(['number' => 11, 'html_url' => $project->repository_url.'/pull/11']);
        $github->shouldReceive('enableRepairAutoMerge')->once()->andThrow(new \RuntimeException('Auto-merge is disabled for this repository.'));
        $github->shouldReceive('markPullRequestReady')->once()->with($project->repository_url, 11, $commitSha);
        $github->shouldReceive('mergePullRequest')->once()->with($project->repository_url, 11, $commitSha, 'main', $sha)
            ->andReturn(['sha' => str_repeat('d', 40), 'merged' => true]);

        app(QaAgent::class)->run($run->id);

        $run->refresh();
        $this->assertSame('ready_for_review', $run->status);
        $this->assertSame('merged', $run->report['publication_state']);
        $this->assertSame($project->repository_url.'/pull/11', $run->pr_url);
    }

    public function test_changes_page_surfaces_clear_write_access_notice_instead_of_hiding_pr_path(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $sha = str_repeat('b', 40);
        $project = Project::factory()->for($owner)->local()->create([
            'repository_url' => 'https://github.com/demo/read-only-app',
            'deployed_sha' => $sha,
            'repair_policy' => 'suggest_only',
        ]);
        app(RepositoryAccess::class)->grant($owner, 'demo/read-only-app', write: false);

        $run = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECK_AND_FIX,
            'status' => 'suggestion_ready',
            'base_sha' => $sha,
            'patch_files' => ['public/app.css' => 'body { overflow-x: hidden; }'],
            'report' => ['patch_repository' => $project->repository_url],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readWorkspaceFile')->andReturn(['content' => 'body {}']);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes',
            'projectId' => $project->id,
            'runId' => $run->id,
        ])
            ->assertSee(__('repository-workspace.publish_needs_write_access'))
            ->assertSee(__('dashboard-panels.github.account_settings'));
    }

    public function test_qa_finding_partial_renders_preview_artifact_screenshots_code_snippets_github_links_and_references(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['repository_url' => 'https://github.com/demo/app']);
        $run = QaRun::factory()->for($project)->create();
        $enricher = app(FindingEvidenceEnricher::class);
        $snippet = $enricher->extractSnippet("<?php\n\$debug = true;\nreturn \$debug;\n", 2);
        $finding = $run->findings()->create([
            'title' => 'Hardcoded debug flag and broken layout',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Safe production defaults',
            'actual' => 'Debug enabled and layout overflows',
            'evidence' => [
                'sector' => 'security',
                'category' => 'security',
                'rule' => 'debug_default',
                'path' => 'config/app.php',
                'line' => 2,
                'preview_artifact' => 'browser-session-preview-7.png',
                'code_snippet' => $snippet,
                'source_url' => $enricher->githubPermalink($project->repository_url, str_repeat('a', 40), 'config/app.php', 2),
                'observed_headers' => ['content-security-policy' => null, 'x-content-type-options' => 'nosniff'],
                'references' => $enricher->referencesFor(['rule' => 'debug_default', 'sector' => 'security']),
            ],
        ]);

        $html = view('partials.qa-finding', ['finding' => $finding, 'run' => $run])->render();

        $this->assertStringContainsString('browser-session-preview-7.png', $html);
        $this->assertStringContainsString('finding-screenshot-thumb', $html);
        $this->assertStringContainsString('&gt; 2 | $debug = true;', $html);
        $this->assertStringContainsString('https://github.com/demo/app/blob/'.str_repeat('a', 40).'/config/app.php#L2', $html);
        $this->assertStringContainsString('https://laravel.com/docs/deployment#debug-mode', $html);
        $this->assertStringContainsString('content-security-policy: missing', $html);
    }

    public function test_guided_browser_review_nudges_premature_finish_when_under_ten_actions_and_unvisited_routes_exist(): void
    {
        config(['autoqa.browser_min_actions' => 10, 'autoqa.max_steps' => 40]);

        $run = QaRun::factory()->create(['qa_sectors' => ['ui', 'ux']]);
        $homeUrl = rtrim($run->project->website_url, '/').'/';
        $aboutUrl = rtrim($run->project->website_url, '/').'/about';
        $pageHome = [
            'url' => $homeUrl,
            'title' => 'Home',
            'document_status' => 200,
            'elements' => [['id' => 'e1-1', 'tag' => 'a', 'label' => 'About', 'text' => 'About', 'read_only_url' => $aboutUrl]],
        ];
        $pageAbout = [
            'url' => $aboutUrl,
            'title' => 'About',
            'document_status' => 200,
            'elements' => [],
        ];

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'depth-1', 'snapshot' => $pageHome, 'preview_artifact' => 'browser-depth-preview-1.png']);
        $browser->shouldReceive('act')->once()->with('depth-1', ['tool' => 'inspect_page'])->andReturn(['snapshot' => $pageHome, 'preview_artifact' => 'browser-depth-preview-2.png']);
        $browser->shouldReceive('act')->once()->with('depth-1', ['tool' => 'navigate', 'url' => $aboutUrl])->andReturn(['snapshot' => $pageAbout, 'preview_artifact' => 'browser-depth-preview-3.png']);
        $browser->shouldReceive('guidedEvents')->once()->with('depth-1')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('depth-1')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturn([
            'assistant' => 't1',
            'calls' => [
                ['id' => 'a1', 'name' => 'inspect_page', 'arguments' => []],
                ['id' => 'a2', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Stopping early after 1 action.']],
            ],
        ]);
        $model->shouldReceive('toolTurn')->once()->ordered()->andReturnUsing(function (string $system, string $initial, array $history) use ($aboutUrl): array {
            $finishOutput = $history[0]['results'][1]['output'];
            $this->assertFalse($finishOutput['completed']);
            $this->assertTrue($finishOutput['needs_deeper_coverage']);
            $this->assertContains($aboutUrl, $finishOutput['unvisited_links']);

            return [
                'assistant' => 't2',
                'calls' => [
                    ['id' => 'a3', 'name' => 'navigate', 'arguments' => ['url' => $aboutUrl]],
                    ['id' => 'a4', 'name' => 'finish_qa', 'arguments' => ['summary' => 'Explored both home and about pages thoroughly.']],
                ],
            ];
        });

        $result = app(GuidedBrowserReview::class)->review($run, static fn () => null, static fn () => null);

        $this->assertSame('Explored both home and about pages thoroughly.', $result['summary']);
        $this->assertSame([$homeUrl, $aboutUrl], $result['checked_pages']);
        $this->assertSame(2, $result['budget']['browser_actions']);
    }

    public function test_evidence_controller_serves_finding_preview_artifact_when_primary_artifact_is_absent(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create();
        $filename = 'browser-preview-finding-test-'.substr(md5((string) microtime(true)), 0, 8).'.png';
        $directory = storage_path('app/private/evidence');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        file_put_contents($path, $png);

        try {
            Finding::query()->create([
                'run_id' => $run->id,
                'severity' => 'medium',
                'title' => 'Screenshot evidence via preview_artifact',
                'expected' => 'Visible screenshot thumbnail.',
                'actual' => 'Captured preview artifact.',
                'evidence' => [
                    'preview_artifact' => $filename,
                    'url' => 'https://example.test/dashboard',
                ],
            ]);

            $response = $this->actingAs($user)->get(route('runs.evidence', [$run, $filename]));
            $response->assertOk();
            $response->assertHeader('Content-Type', 'image/png');
        } finally {
            @unlink($path);
        }
    }

    public function test_changes_page_renders_model_diagnosis_as_sanitized_markdown(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $sha = str_repeat('e', 40);
        $project = Project::factory()->for($owner)->local()->create([
            'repository_url' => 'https://github.com/demo/markdown-app',
            'deployed_sha' => $sha,
            'base_branch' => 'main',
        ]);
        app(RepositoryAccess::class)->grant($owner, 'demo/markdown-app', write: true);

        $run = QaRun::factory()->for($project)->create([
            'run_mode' => QaRun::CHECK_AND_FIX,
            'status' => 'suggestion_ready',
            'base_sha' => $sha,
            'patch_files' => [
                'public/dashboard.js' => "function applyFilters() { return true; }\n",
            ],
            'report' => [
                'patch_repository' => $project->repository_url,
                'base_branch' => 'main',
                'diagnosis' => 'Verified fixes: 1. **Dashboard JavaScript (`public/dashboard.js`)**: - Normalized `.toLowerCase()` in `applyFilters()`.',
            ],
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readWorkspaceFile')->andReturn(['content' => "function applyFilters() { return false; }\n"]);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes',
            'projectId' => $project->id,
            'runId' => $run->id,
        ])
            ->assertSeeHtml('<strong>Dashboard JavaScript (<code>public/dashboard.js</code>)</strong>')
            ->assertSeeHtml('<li>Normalized <code>.toLowerCase()</code> in <code>applyFilters()</code>.</li>')
            ->assertDontSee('**Dashboard JavaScript');
    }
}
