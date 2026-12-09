<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Livewire\RepositoryWorkspace;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\GitHub\GitHubAppClient;
use App\Services\QaAgent;
use App\Services\RepairSandbox;
use App\Services\RepositoryReview;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class NativeRepairWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['frontend/panels/Overview.tsx', 'export const width = 1200;', 'export const width = "100%";', 'ui', false])]
    #[TestWith(['app/Http/Controllers/SummaryController.php', '<?php return response("Error", 500);', '<?php return response("Summary", 200);', 'backend', false])]
    #[TestWith(['frontend/panels/Overview.tsx', 'export const width = 1200;', 'export const width = "100%";', 'ui', true])]
    #[TestWith(['routes/info.php', '<?php return response("Error", 500);', '<?php return response("Info", 200);', 'backend', false, true])]
    public function test_native_dispatch_recovers_from_rejected_edit_and_retains_authenticated_review_diff(string $path, string $before, string $after, string $sector, bool $cancel, bool $verify = false): void
    {
        $this->withoutVite();
        Queue::fake();
        $owner = User::factory()->create(['model_provider' => 'openai', 'model_name' => 'fixture-owner-model', 'model_api_key' => 'fixture-model-key-abc']);
        $other = User::factory()->create(['model_provider' => 'openai', 'model_name' => 'other-model', 'model_api_key' => 'other-model-key-def']);
        $url = 'http://127.0.0.1:9000';
        $sha = str_repeat('a', 40);
        $repo = 'https://github.com/fixture/repair';
        config([
            'autoqa.local_targets' => [$url],
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => str_repeat('t', 32),
            'repository-access.grants' => [$owner->id => ['fixture/repair']],
        ]);
        Livewire::actingAs($owner)->test(Dashboard::class)
            ->set('name', 'Fixture QA')
            ->set('websiteUrl', $url)
            ->set('targetMode', 'local')
            ->set('repositoryUrl', $repo)
            ->set('deployedSha', $sha)
            ->set('baseBranch', 'trunk')
            ->call('saveProject')->assertHasNoErrors()
            ->set('runMode', QaRun::CHECK_AND_FIX)
            ->set('runSectors', [$sector])
            ->call('startRun')->assertHasNoErrors();
        $project = Project::query()->where('user_id', $owner->id)->sole();
        Project::factory()->for($other)->create(['name' => $project->name]);
        $run = $project->runs()->sole();
        $this->assertSame('review_first', $run->report['setup']['publication']);

        $github = $this->mock(GitHubAppClient::class);
        $tree = [['path' => $path, 'size' => strlen($before)]];
        $testPath = 'tests/Feature/InfoPageTest.php';
        $testSource = '<?php class InfoPageTest extends \\Tests\\TestCase { public function test_info(): void { $this->get("/info")->assertOk(); } }';
        if ($verify) {
            $tree[] = ['path' => 'composer.json', 'size' => 120];
            $tree[] = ['path' => 'phpunit.xml', 'size' => 120];
            $sandbox = $this->mock(RepairSandbox::class);
            $sandbox->shouldReceive('ready')->andReturn(true);
            $sandbox->shouldReceive('verify')->once()->ordered()
                ->withArgs(fn ($candidateRun, $files, $test, $actions): bool => $candidateRun->id === $run->id && $test === $testPath && $files[$test] === $testSource && $actions === [])
                ->andReturn(['passed' => false, 'failure_stage' => 'baseline_regression_assertion',
                    'checks' => ['baseline_regression_assertion' => ['tests' => 1, 'errors' => 1]], 'message' => 'Fixture did not finish setup.']);
            $sandbox->shouldReceive('verify')->once()->ordered()
                ->withArgs(fn ($candidateRun, $files, $test, $actions): bool => $candidateRun->id === $run->id && $files[$test] !== $testSource && $actions === [])
                ->andReturn(['passed' => false, 'regression_passed' => true, 'message' => 'Regression passed with the corrected test.']);
        }
        $github->shouldReceive('repositoryTree')->with($repo, $sha)->andReturn($tree);
        $github->shouldReceive('readFiles')->once()->with($repo, $sha, [$path])->andReturn([$path => $before]);
        $github->shouldNotReceive('commitRepair');
        $github->shouldNotReceive('createDraftPullRequest');
        $repositoryReview = $this->mock(RepositoryReview::class);
        $repositoryReview->shouldReceive('review')->andReturn(['findings' => [], 'coverage' => ['source_status' => 'reviewed']]);
        $github->shouldReceive('listPullRequests')->andReturn(['items' => [], 'has_more' => false]);

        $calls = 0;
        $snapshot = ['url' => $url.'/', 'source_sha' => $sha, 'elements' => [], 'document_status' => $sector === 'backend' ? 500 : 200];
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:3001/sessions*' => function (Request $request) use ($snapshot, $run) {
                $this->assertTrue($request->hasHeader('X-Trace-Diagnostic', $run->diagnostic_id));

                return Http::response(['session_id' => 'repair-session', 'snapshot' => $snapshot, 'assertion' => ['type' => 'page', 'passed' => true],
                    'frontend' => ['viewports' => ['desktop' => ['horizontal_overflow_px' => 0], 'mobile' => ['horizontal_overflow_px' => 260]],
                        'findings' => [['code' => 'horizontal_overflow', 'count' => 260, 'viewport' => 'mobile']]]]);
            },
            'https://api.openai.com/*' => function (Request $request) use (&$calls, $run, $owner, $path, $before, $after, $cancel, $verify, $testPath, $testSource) {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$owner->model_api_key));
                $this->assertSame($owner->model_name, $request['model']);
                $this->assertContains('stage_edit', array_column(array_column($request['tools'], 'function'), 'name'));
                $findingId = $run->findings()->sole()->id;
                $calls++;
                $previous = array_values(array_filter($request['messages'], fn (array $message): bool => $message['role'] === 'tool'));
                if ($calls === 3) {
                    $this->assertSame('call_2', $previous[1]['tool_call_id']);
                    $this->assertSame('stale_or_ambiguous_anchor', json_decode($previous[1]['content'], true)['code']);
                }
                if ($calls === 5 && ! $verify) {
                    $this->assertSame(['status' => 'unavailable', 'code' => 'no_supported_regression'], json_decode($previous[3]['content'], true));
                    if ($cancel) {
                        $run->fresh()->update(['status' => 'cancelled', 'finished_at' => now()]);
                    }
                }
                if ($verify && $calls === 6) {
                    $failedCheck = json_decode($previous[4]['content'], true);
                    $this->assertSame('baseline_regression_assertion', $failedCheck['failure_stage']);
                    $this->assertSame(1, $failedCheck['checks']['baseline_regression_assertion']['errors']);
                }
                [$name, $arguments] = match ($calls) {
                    1 => ['read_source', ['path' => $path, 'start' => 1, 'lines' => 20]],
                    2 => ['stage_edit', ['path' => $path, 'before' => 'stale text', 'after' => $after, 'finding_ids' => [$findingId]]],
                    3 => ['stage_edit', ['path' => $path, 'before' => $before, 'after' => $after, 'finding_ids' => [$findingId]]],
                    4 => $verify ? ['stage_regression', ['path' => $testPath, 'source' => $testSource]] : ['verify_candidate', []],
                    5 => $verify ? ['verify_candidate', []] : ['finish_repair', ['diagnosis' => 'The observed result matches the pinned application source.', 'finding_ids' => [$findingId]]],
                    6 => ['stage_regression', ['path' => $testPath, 'source' => str_replace('->assertOk()', '->assertSee("Info")', $testSource)]],
                    7 => ['verify_candidate', []],
                    8 => ['finish_repair', ['diagnosis' => 'The observed response matches the pinned route handler.', 'finding_ids' => [$findingId]]],
                    default => throw new RuntimeException('Unexpected fixture model turn.'),
                };

                return Http::response(['choices' => [['finish_reason' => 'tool_calls', 'message' => [
                    'role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => 'call_'.$calls, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)],
                    ]],
                ]]]]);
            },
        ]);

        // A browser signed into another account does not change the queued run's operator.
        $this->actingAs($other);
        (new ExecuteQaRun($run->id))->handle(app(QaAgent::class));
        $run->refresh();
        $this->assertSame($cancel ? 'cancelled' : 'suggestion_ready', $run->status, $run->error ?? ($run->report['repair_outcome']['detail'] ?? ''));
        $this->assertSame($after, $run->patch_files[$path]);
        $this->assertSame($verify ? 'regression_passed' : 'unavailable', $run->verification['status']);
        $this->assertSame($verify ? 3 : 1, $run->repairCandidates()->count());
        $candidate = $run->repairCandidates()->latest('id')->firstOrFail();
        $this->assertSame($sha, $candidate->source_sha);
        if ($verify) {
            $this->assertSame(1, $run->repairCandidates()->where('verification->status', 'failed')->count());
        }
        $rule = $sector === 'ui' ? 'ui.responsive-reflow' : 'backend.page-http-response';
        $this->assertSame('failed', $run->report['rule_results'][$rule]['status']);
        $this->assertSame($verify ? 8 : 5, $calls);
        if ($cancel) {
            return;
        }
        $this->assertSame([$run->findings()->sole()->id], $run->report['proposal_targets']);
        $this->assertSame([$run->findings()->sole()->id], $run->report['rule_results'][$rule]['finding_ids']);

        $link = route('projects.workspace', [$project, 'changes', $run->id, 'candidate' => $candidate->id]);
        $this->get($link)->assertNotFound();
        $this->actingAs($owner)->get(route('projects.workspace', [$project, 'runs', $run->id]))
            ->assertOk()->assertSee($link, false)->assertSee('Run #1');
        $github->shouldReceive('readWorkspaceFile')->once()->with($repo, $sha, $path)
            ->andReturn(['content' => $before]);
        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, ['section' => 'changes', 'projectId' => $project->id, 'runId' => $run->id,
            'candidateId' => $candidate->id])
            ->call('openRepositoryChange', $path)->assertSee($before)->assertSee($after);
    }
}
