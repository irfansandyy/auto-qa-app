<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Livewire\RepositoryWorkspace;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAppClient;
use App\Services\QaAgent;
use App\Services\RepositoryAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TraceWorkspaceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['autoqa.browser_worker_token' => str_repeat('x', 32)]);
    }

    public function test_canonical_slugs_keep_legacy_selection_and_reject_another_operator_or_project(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['name' => 'Équipe']);
        $duplicate = Project::factory()->for($other)->create(['name' => 'ÉQUIPE']);
        $numeric = Project::factory()->for($owner)->create(['name' => '123']);
        $unicode = Project::factory()->for($owner)->create(['name' => '测试项目']);
        $run = QaRun::factory()->for($project)->create(['status' => 'completed']);
        $wrongRun = QaRun::factory()->for($numeric)->create();

        $this->assertNotSame($project->slug, $duplicate->slug);
        $this->assertStringStartsWith('equipe-', $project->slug);
        $this->assertFalse(ctype_digit($numeric->slug));
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $unicode->slug);
        $slug = $project->slug;
        $project->update(['name' => 'Renamed']);
        $this->assertSame($slug, $project->fresh()->slug);

        $canonical = route('projects.workspace', [$project, 'runs', $run->publicReference(), 'history' => 2]);
        $legacy = '/projects/'.$project->id.'/runs/'.$run->id.'?history=2';
        $this->actingAs($owner)->get($legacy)->assertRedirect($canonical);
        $this->get('/projects/'.$project->slug.'/runs/'.$run->id.'?history=2')->assertRedirect($canonical);
        $this->get($canonical)->assertOk()->assertSee('Run #1')->assertSee('Renamed')->assertDontSee($run->diagnostic_id);
        $this->get(route('projects.workspace', [$project, 'runs', $wrongRun->id]))->assertNotFound();
        $this->get(route('projects.workspace', [$duplicate, 'runs']))->assertNotFound();

        $this->actingAs($other)->get($legacy)->assertNotFound();
        $this->get($canonical)->assertNotFound();
        $this->get(route('runs.guided-trace', $run))->assertNotFound();
    }

    public function test_history_pages_and_polling_keep_an_explicit_run_selected_across_interleaved_starts(): void
    {
        Queue::fake();
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create(['repository_url' => null]);
        $other = Project::factory()->for($operator)->create(['repository_url' => null]);
        $earliest = null;
        for ($index = 1; $index <= 22; $index++) {
            $run = QaRun::factory()->for($project)->create(['status' => $index === 2 ? 'cancelled' : 'completed']);
            $earliest ??= $run;
            $this->assertSame($index, $run->number);
            $this->assertSame($index, QaRun::factory()->for($other)->create(['status' => 'completed'])->number);
        }

        $component = Livewire::actingAs($operator)->test(Dashboard::class, ['projectSlug' => $project->slug, 'section' => 'runs', 'runId' => $earliest->publicReference()])
            ->assertSee('Run #22')
            ->call('changeHistoryPage', 2)->assertSet('selectedRunId', $earliest->id)
            ->assertSee('Run #2')->assertDontSee('Run #22')
            ->call('startRun')->assertHasNoErrors()
            ->call('refreshRunStatus')->assertSet('selectedRunId', $earliest->id);
        $queued = $project->runs()->firstOrFail();
        $this->assertSame(23, $queued->number);
        $component->call('startRun')->assertHasErrors('run');
        $this->assertSame(23, $project->fresh()->run_sequence);
        $this->assertSame(22, $other->fresh()->run_sequence);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_changes_identifies_the_older_available_proposal_and_explains_an_explicit_empty_run(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        app(RepositoryAccess::class)->grant($owner, 'example/laravel-demo');
        $candidate = QaRun::factory()->for($project)->create(['status' => 'suggestion_ready',
            'patch_files' => ['app/Reports.php' => '<?php return "updated";'],
            'report' => ['patch_repository' => $project->repository_url]]);
        $failed = QaRun::factory()->for($project)->create(['status' => 'report_ready',
            'report' => ['repair_outcome' => ['detail' => 'The source anchor was absent.']]]);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, ['projectId' => $project->id, 'section' => 'changes'])
            ->assertSet('repositoryChangeRunId', $candidate->id)
            ->assertSee('Run #1')
            ->assertSee(__('qa-workflow.latest_proposal'))
            ->assertSee('app/Reports.php');
        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, ['projectId' => $project->id, 'section' => 'changes', 'runId' => $failed->id])
            ->assertSet('repositoryChangeRunId', $failed->id)
            ->assertSee('Run #2')
            ->assertSee('The source anchor was absent.')
            ->assertDontSee('app/Reports.php');
    }

    public function test_rule_browsing_survives_navigation_and_stays_separate_from_project_focus(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['qa_sectors' => ['backend']]);
        $component = Livewire::actingAs($owner)->test(Dashboard::class, ['projectSlug' => $project->slug, 'section' => 'rules']);
        $component->set('ruleSearch', 'keyboard')->set('ruleSector', 'accessibility')->call('changeRulePage', 2);
        $this->get(route('projects.workspace', [$project, 'runs']))->assertOk();
        $this->get(route('projects.workspace', [$project, 'rules']))->assertOk()->assertSeeHtml('value="keyboard"');
        $this->get(route('projects.workspace', [$project, 'rules', 'q' => 'overflow']))->assertOk()->assertSeeHtml('value="overflow"');
        $this->assertSame(['backend'], $project->fresh()->qa_sectors);
    }

    public function test_saved_website_account_is_encrypted_scoped_and_reused_without_granting_writes(): void
    {
        Queue::fake([ExecuteQaRun::class]);
        $operator = User::factory()->create();
        $other = User::factory()->create();
        $settings = ['repository_url' => null, 'qa_sectors' => ['ux']];
        $project = Project::factory()->for($operator)->create($settings);
        $second = Project::factory()->for($operator)->create($settings);
        $foreign = Project::factory()->for($other)->create($settings);
        $params = ['projectSlug' => $project->slug, 'section' => 'runs'];
        $email = 'qa-account@example.test';
        $password = 'first-synthetic-password!';
        $secret = 'synthetic-workspace-secret!';
        $replacement = 'replacement-workspace-secret!';
        $fields = [
            ['label' => 'Organization', 'value' => 'QA fixtures', 'type' => 'text'],
            ['label' => 'Access token', 'value' => $secret, 'type' => 'text'],
        ];
        Livewire::actingAs($operator)->test(Dashboard::class, $params)
            ->call('saveWebsiteTestAccount', $email, $password, $fields)->assertHasNoErrors();

        $saved = $project->fresh();
        $this->assertSame('secret', $saved->website_test_account['fields'][1]['type']);
        $this->assertArrayNotHasKey('website_test_account', $saved->toArray());
        $this->assertStringNotContainsString($password, $saved->getRawOriginal('website_test_account'));
        $this->assertStringNotContainsString($secret, $saved->getRawOriginal('website_test_account'));

        $component = Livewire::actingAs($operator)->test(Dashboard::class, $params)
            ->assertSee('QA fixtures')->assertDontSee($password)->assertDontSee($secret)
            ->call('startRun', '', '', [], true)->assertHasNoErrors();
        $firstRun = $project->runs()->firstOrFail();
        $this->assertSame($secret, $firstRun->target_credentials['fields'][1]['value']);
        $this->assertFalse($firstRun->allow_test_writes);
        $firstRun->update(['status' => 'completed']);

        $component->call('saveWebsiteTestAccount', $email, '', [
            ['label' => 'Access token', 'value' => $replacement, 'type' => 'secret', 'original' => 'Access token'],
        ], true)->assertHasNoErrors()
            ->call('startRun', '', '', [], true)->assertHasNoErrors();
        $secondRun = $project->runs()->firstOrFail();
        $this->assertSame($password, $secondRun->target_credentials['password']);
        $this->assertSame([['label' => 'Access token', 'value' => $replacement]], $secondRun->target_credentials['fields']);
        $this->assertFalse($secondRun->allow_test_writes);
        Queue::assertPushed(ExecuteQaRun::class, 2);

        Livewire::actingAs($operator)->test(Dashboard::class, ['projectSlug' => $second->slug, 'section' => 'runs'])
            ->assertDontSee($email)->call('startRun', '', '', [], true)->assertHasErrors('testEmail');
        $this->actingAs($other)->get(route('projects.workspace', [$project, 'runs']))->assertNotFound();
        $this->get(route('projects.workspace', [$foreign, 'runs']))->assertDontSee($email);
        Livewire::actingAs($operator)->test(Dashboard::class, $params)
            ->call('removeWebsiteTestAccount')->assertHasNoErrors()->assertDontSee($email);
        $this->assertNull($project->fresh()->website_test_account);
    }

    public function test_username_only_test_account_is_saved_and_reused_without_exposing_secrets(): void
    {
        Queue::fake([ExecuteQaRun::class]);
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create(['repository_url' => null, 'qa_sectors' => ['ux']]);
        $username = 'qa-operator';
        $password = 'username-synthetic-password!';
        $params = ['projectSlug' => $project->slug, 'section' => 'runs'];

        Livewire::actingAs($operator)->test(Dashboard::class, $params)
            ->call('saveWebsiteTestAccount', '', $password, [], false, false, $username)
            ->assertHasNoErrors()
            ->assertSee($username)
            ->assertDontSee($password);

        $saved = $project->fresh();
        $this->assertSame($username, $saved->website_test_account['username']);
        $this->assertStringNotContainsString($password, $saved->getRawOriginal('website_test_account'));
        $this->assertArrayNotHasKey('website_test_account', $saved->toArray());

        Livewire::actingAs($operator)->test(Dashboard::class, $params)
            ->call('startRun', '', '', [], true)->assertHasNoErrors();

        $run = $project->runs()->firstOrFail();
        $this->assertSame($username, $run->target_credentials['username']);
        $this->assertSame($password, $run->target_credentials['password']);
    }

    public function test_settings_conflicts_preserve_newer_state_and_launch_snapshots_exclude_test_account_values(): void
    {
        Queue::fake();
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create(['repository_url' => null]);
        $first = Livewire::actingAs($operator)->test(Dashboard::class);
        $stale = Livewire::actingAs($operator)->test(Dashboard::class);
        $secret = 'disposable-custom-value-92!';

        $first->set('runGuidance', 'Compare narrow layouts with '.$secret)
            ->set('reviewDepth', 'standard')
            ->set('publicationMode', 'auto_merge')
            ->set('runSectors', ['ui', 'backend'])
            ->call('saveRunSetup', [$secret])->assertHasNoErrors();
        $stale->set('reviewDepth', 'extended')->call('saveRunSetup')->assertHasErrors('runSetup')
            ->assertSet('reviewDepth', 'standard');
        $new = Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertSet('runGuidance', 'Compare narrow layouts with [redacted]')
            ->assertSet('reviewDepth', 'standard')
            ->assertSet('publicationMode', 'auto_merge')
            ->assertSet('runSectors', ['ui', 'backend'])
            ->assertSet('allowTestWrites', false);
        $new->call('startRun')->assertHasNoErrors()
            ->set('runGuidance', 'Check a different task')->call('saveRunSetup')->assertHasNoErrors();

        $run = $project->runs()->firstOrFail();
        $this->assertSame('Compare narrow layouts with [redacted]', $run->report['setup']['guidance']);
        $this->assertNull($run->report['setup']['publication']);
        $this->assertSame(['ui', 'backend'], $run->qaSectors());
        $this->assertStringNotContainsString($secret, json_encode($project->fresh()->run_preferences));
        $this->assertStringNotContainsString($secret, json_encode($run->report));
        $new->call('resetRunSetup')->assertSet('runGuidance', '');
        $this->assertSame('standard', $run->fresh()->review_depth);
    }

    public function test_changes_view_separates_evidence_gates_publication_on_exact_candidate_and_links_empty_runs(): void
    {
        Queue::fake([ExecuteQaRun::class]);
        $owner = User::factory()->create();
        $sha = str_repeat('a', 40);
        $project = Project::factory()->for($owner)->publishing()->create([
            'repository_url' => 'https://github.com/example/trace-demo',
            'deployed_sha' => $sha,
            'base_branch' => 'main',
        ]);
        app(RepositoryAccess::class)->grant($owner, 'example/trace-demo', write: true);
        $files = ['resources/views/app.blade.php' => "<main>Fixed</main>\n"];
        $verification = [
            'passed' => true, 'status' => 'passed', 'source_sha' => $sha,
            'patch_sha256' => hash('sha256', json_encode($files)),
            'baseline_suite' => true, 'baseline_regression_assertion' => true,
            'patched_regression' => true, 'patched_suite' => true,
            'original_replay' => true, 'control_replay' => true,
        ];
        $proposalRun = QaRun::factory()->for($project)->create([
            'status' => 'ready_to_publish',
            'run_mode' => QaRun::CHECK_AND_FIX,
            'base_sha' => $sha,
            'patch_files' => $files,
            'verification' => $verification,
            'report' => [
                'patch_repository' => $project->repository_url,
                'base_branch' => 'main',
                'diagnosis' => 'Keep the primary container inside the mobile viewport.',
            ],
        ]);
        $draftFiles = ['resources/views/app.blade.php' => "<main>Draft</main>\n"];
        $olderCandidate = $proposalRun->repairCandidates()->create([
            'digest' => hash('sha256', json_encode($draftFiles)),
            'source_sha' => $sha,
            'files' => $draftFiles,
            'finding_ids' => [],
            'verification' => ['status' => 'failed', 'passed' => false, 'message' => 'Older attempt failed regression.'],
        ]);
        $finalCandidate = $proposalRun->repairCandidates()->create([
            'digest' => hash('sha256', json_encode($files)),
            'source_sha' => $sha,
            'files' => $files,
            'finding_ids' => [],
            'verification' => $verification,
        ]);
        $proposalRun->update(['report' => [...$proposalRun->report, 'candidate_id' => $finalCandidate->id]]);
        $finding = $proposalRun->findings()->create([
            'title' => 'Horizontal overflow on mobile checkout',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Fits 390px',
            'actual' => 'Overflows 32px',
        ]);
        $emptyRun = QaRun::factory()->for($project)->create([
            'status' => 'report_ready',
            'run_mode' => QaRun::CHECK_AND_FIX,
            'report' => ['repair_outcome' => ['code' => 'no_edit_staged', 'detail' => 'No edit supported by evidence.']],
        ]);
        $emptyRun->findings()->create([
            'title' => 'Missing focus outline on menu trigger',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'Visible focus outline',
            'actual' => 'Outline suppressed',
        ]);

        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('readWorkspaceFile')->with($project->repository_url, $sha, 'resources/views/app.blade.php')
            ->andReturn(['path' => 'resources/views/app.blade.php', 'sha' => str_repeat('b', 40), 'content' => "<main>Broken</main>\n", 'editable' => true]);

        $this->actingAs($owner)->get(route('projects.workspace', [$project, 'changes', $proposalRun->publicReference()]))
            ->assertOk()
            ->assertSee('repositoryRunId&quot;:'.$proposalRun->id, false);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes', 'projectId' => $project->id, 'runId' => $proposalRun->id,
        ])
            ->assertSee('Run #1')
            ->assertSee('Horizontal overflow on mobile checkout')
            ->assertSee('Keep the primary container inside the mobile viewport.')
            ->assertSee('Create draft pull request')
            ->assertSee('#finding-'.$finding->id, false);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes', 'projectId' => $project->id, 'runId' => $proposalRun->id, 'candidateId' => $olderCandidate->id,
        ])
            ->assertSee('Older attempt failed regression.')
            ->assertDontSee('Create draft pull request')
            ->call('publishReviewedRepair', false)->assertForbidden();

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes', 'projectId' => $project->id, 'runId' => $proposalRun->id,
        ])->call('publishReviewedRepair', false)->assertHasNoErrors();
        Queue::assertPushed(ExecuteQaRun::class, fn (ExecuteQaRun $job) => $proposalRun->fresh()->status === 'publication_queued');

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, [
            'section' => 'changes', 'projectId' => $project->id, 'runId' => $emptyRun->id,
        ])
            ->assertSee('Run #2')
            ->assertSee('No edit supported by evidence.')
            ->assertSee(route('projects.workspace', [$project, 'runs', $emptyRun->publicReference()]), false)
            ->assertSee('#findings', false);
    }

    public function test_deliberate_run_failure_is_traceable_by_public_project_slug_and_run_number_without_exposing_uuid(): void
    {
        config(['autoqa.local_targets' => ['http://127.0.0.1:8080']]);
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->local()->create(['name' => 'Trace Staging']);
        $run = QaRun::factory()->for($project)->create(['automatic' => false, 'advanced' => false]);
        $logPath = storage_path('logs/trace-'.now()->format('Y-m-d').'.log');
        @unlink($logPath);

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('ready')->andReturnTrue();
        $browser->shouldReceive('start')->once()->andThrow(new \RuntimeException('Deliberate staging failure'));

        app(QaAgent::class)->run($run->id);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->actingAs($owner)->get(route('projects.workspace', [$project, 'runs', $run->publicReference()]))
            ->assertOk()
            ->assertSee('Run #'.$run->number)
            ->assertDontSee($run->diagnostic_id);

        $this->assertFileExists($logPath);
        $lines = file_get_contents($logPath) ?: '';
        $this->assertStringContainsString('"project_slug":"'.$project->slug.'"', $lines);
        $this->assertStringContainsString('"run_number":'.$run->number, $lines);
        $this->assertStringContainsString('"diagnostic_id":"'.$run->diagnostic_id.'"', $lines);
        @unlink($logPath);
    }
}
