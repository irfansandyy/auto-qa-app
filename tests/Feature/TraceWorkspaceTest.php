<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Livewire\RepositoryWorkspace;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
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

        $canonical = route('projects.workspace', [$project, 'runs', $run->id, 'history' => 2]);
        $legacy = '/projects/'.$project->id.'/runs/'.$run->id.'?history=2';
        $this->actingAs($owner)->get($legacy)->assertRedirect($canonical);
        $this->get($canonical)->assertOk()->assertSee('Run #1')->assertSee('Renamed');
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

        $component = Livewire::actingAs($operator)->test(Dashboard::class, ['projectSlug' => $project->slug, 'section' => 'runs', 'runId' => $earliest->id])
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
        config(['repository-access.grants' => [$owner->id => ['example/laravel-demo']]]);
        $candidate = QaRun::factory()->for($project)->create(['status' => 'suggestion_ready',
            'patch_files' => ['app/Reports.php' => '<?php return "updated";'],
            'report' => ['patch_repository' => $project->repository_url]]);
        $failed = QaRun::factory()->for($project)->create(['status' => 'report_ready',
            'report' => ['repair_outcome' => ['detail' => 'The source anchor was absent.']]]);

        Livewire::actingAs($owner)->test(RepositoryWorkspace::class, ['projectId' => $project->id, 'section' => 'changes'])
            ->assertSet('repositoryChangeRunId', $candidate->id)
            ->assertSee('Run #1')
            ->assertSee(__('qa-workflow.latest_proposal_context'))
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
}
