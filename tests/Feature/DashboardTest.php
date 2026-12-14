<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\GitHub\GitHubAppClient;
use App\Services\RepositoryAccess;
use App\Services\TargetPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'autoqa.local_targets' => ['http://127.0.0.1:9000'],
            'autoqa.model_url' => 'http://127.0.0.1:8080/v1',
            'autoqa.gemini_api_keys' => ['fixture-server-key'],
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => str_repeat('t', 32),
        ]);
    }

    public function test_dashboard_redirects_unauthenticated_visitors(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect(route('login'));
    }

    public function test_dashboard_only_shows_operator_owned_projects(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create(['name' => 'Visible project']);
        Project::factory()->create(['name' => 'Another operator private project']);

        $response = $this->actingAs($operator)->get('/dashboard');

        $response->assertOk()->assertSee('Visible project')->assertDontSee('Another operator private project');
    }

    public function test_project_dropdown_can_open_runs_from_project_management(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'First project']);
        $selected = Project::factory()->for($user)->create(['name' => 'Selected project']);

        Livewire::actingAs($user)->test(Dashboard::class)
            ->call('newProject')->assertSet('showingProjectForm', true)
            ->call('manageProjects')->assertSet('panel', 'projects')->assertSet('showingProjectForm', false)
            ->call('switchProject', $selected->id)
            ->assertSet('selectedProjectId', $selected->id)
            ->assertSet('panel', 'workspace')
            ->assertSee('Selected project');
    }

    public function test_saving_local_project_records_owner_and_explicit_repair_policy_without_test_instructions(): void
    {
        $operator = User::factory()->create();

        $this->mock(TargetPolicy::class)
            ->shouldReceive('assertAllowed')
            ->once()
            ->with('https://student-portal.trycloudflare.com/register', 'public')
            ->andReturnTrue();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertDontSee('What should the agent test?')
            ->assertDontSee('What should happen?')
            ->set('name', 'Student portal')
            ->set('repositoryUrl', 'https://github.com/example/student-portal')
            ->set('localTunnelUrl', 'https://student-portal.trycloudflare.com/register')
            ->set('targetMode', 'local')
            ->set('repairPolicy', 'verified_pr')
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id, 'name' => 'Student portal',
            'repository_url' => 'https://github.com/example/student-portal',
            'website_url' => 'https://student-portal.trycloudflare.com/register',
            'target_mode' => 'public', 'repair_policy' => 'verified_pr',
        ]);
    }

    public function test_project_requires_a_name_and_website(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('saveProject')->assertHasErrors(['name', 'websiteUrl']);

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_run_can_request_verified_repair_only_when_its_project_permits_it(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->local()->publishing()->create();
        $reportOnly = Project::factory()->for($owner)->local()->create(['repository_url' => null, 'repair_policy' => 'report_only']);
        app(RepositoryAccess::class)->grant($owner, 'example/laravel-demo');
        Queue::fake([ExecuteQaRun::class]);

        $component = Livewire::actingAs($owner)->test(Dashboard::class)
            ->assertSet('runMode', QaRun::CHECKS_ONLY)
            ->set('runMode', QaRun::CHECK_AND_FIX)->call('startRun')->assertHasErrors('run');
        $this->assertSame(0, $reportOnly->runs()->count());

        $component->call('switchProject', $project->id)->assertSet('runMode', QaRun::CHECK_AND_FIX)
            ->set('publicationMode', 'review_first')
            ->call('startRun')->assertHasNoErrors();

        $run = $project->runs()->sole();
        $this->assertSame(QaRun::CHECK_AND_FIX, $run->run_mode);
        $this->assertSame('review_first', $run->publication_mode);
        Queue::assertPushed(ExecuteQaRun::class, fn (ExecuteQaRun $job): bool => $job->runId === $run->id);
    }

    public function test_reviewed_repair_publication_is_only_queued_once_for_the_selected_project(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->publishing()->create();
        $files = ['public/fixture.css' => '.fixture { max-width: 100%; }'];
        $repair = QaRun::factory()->for($project)->create(['status' => 'ready_to_publish', 'run_mode' => QaRun::CHECK_AND_FIX,
            'base_sha' => $project->deployed_sha, 'patch_files' => $files,
            'report' => ['patch_repository' => $project->repository_url, 'base_branch' => 'main'],
            'verification' => ['passed' => true, 'source_sha' => $project->deployed_sha, 'patch_sha256' => hash('sha256', json_encode($files)),
                'baseline_suite' => true, 'baseline_regression_assertion' => true, 'patched_regression' => true, 'patched_suite' => true,
                'original_replay' => true, 'control_replay' => true],
        ]);
        app(RepositoryAccess::class)->grant($owner, 'example/laravel-demo', write: true);
        $private = QaRun::factory()->create(['status' => 'ready_to_publish', 'run_mode' => QaRun::CHECK_AND_FIX]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($owner)->test(Dashboard::class)->call('reviewedRepair', $private->id, true)->assertNotFound();
        Livewire::actingAs($owner)->test(Dashboard::class)->call('reviewedRepair', $repair->id, true)->assertHasNoErrors()
            ->call('reviewedRepair', $repair->id, true)->assertHasErrors('publication');

        $this->assertSame('ready_to_publish', $private->fresh()->status);
        $this->assertSame('publication_queued', $repair->fresh()->status);
        $this->assertSame('auto_merge', $repair->fresh()->publication_mode);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_website_only_project_saves_and_queues_an_automatic_run_without_a_model_or_source_binding(): void
    {
        $operator = User::factory()->create();
        config(['autoqa.model_url' => '', 'autoqa.gemini_api_keys' => [], 'autoqa.senopati_api_key' => null]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Website check')
            ->set('websiteUrl', 'https://8.8.8.8/register')
            ->set('baseBranch', 'main')
            ->set('deployedSha', str_repeat('b', 40))
            ->call('saveProject')->assertHasNoErrors()
            ->assertSet('panel', 'projects')
            ->call('setPanel', 'workspace')
            ->assertSee('Start checks')
            ->assertDontSee('The deployed commit is not recorded.')
            ->call('startRun')->assertHasNoErrors();

        $project = Project::query()->sole();
        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'user_id' => $operator->id,
            'repository_url' => null, 'repair_policy' => 'report_only',
            'base_branch' => null, 'deployed_sha' => null,
        ]);
        $this->assertDatabaseHas('qa_runs', [
            'project_id' => $project->id, 'status' => 'queued', 'base_sha' => null, 'automatic' => true,
        ]);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_website_only_connection_check_does_not_contact_github(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->local()->create([
            'repository_url' => null, 'website_url' => 'http://127.0.0.1:9000/register',
            'repair_policy' => 'report_only',
        ]);
        $this->mock(GitHubAppClient::class)->shouldNotReceive('inspectRepository');

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('checkConnection')->assertHasNoErrors()
            ->assertSet('connection.ok', true)
            ->assertSee('This project will produce a report.');
    }

    public function test_a_website_only_project_can_add_a_repository_and_remove_it_again(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create([
            'repository_url' => null, 'website_url' => 'https://8.8.8.8/register',
            'repair_policy' => 'report_only',
        ]);

        $component = Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)->assertSet('repositoryUrl', '')
            ->set('repositoryUrl', 'https://github.com/example/portal')
            ->set('deployedSha', str_repeat('c', 40))
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'repository_url' => 'https://github.com/example/portal',
            'repair_policy' => 'verified_pr', 'deployed_sha' => str_repeat('c', 40),
        ]);

        $component->call('editProject', $project->id)
            ->set('repositoryUrl', '   ')
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'repository_url' => null,
            'repair_policy' => 'report_only', 'deployed_sha' => null,
        ]);
        $this->assertDatabaseCount('projects', 1);
    }

    public function test_a_nonempty_repository_must_still_be_a_github_url(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Website check')
            ->set('repositoryUrl', 'https://gitlab.com/example/portal')
            ->set('websiteUrl', 'https://8.8.8.8/register')
            ->call('saveProject')->assertHasErrors('repositoryUrl')
            ->assertSee('Enter a GitHub repository URL');

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_editing_project_adds_deployed_version_without_creating_duplicate(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create([
            'website_url' => 'https://8.8.8.8', 'deployed_sha' => null,
        ]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)
            ->set('deployedSha', str_repeat('b', 40))
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'user_id' => $operator->id, 'deployed_sha' => str_repeat('b', 40),
        ]);
    }

    public function test_editing_project_rejects_another_operator_project_with_404(): void
    {
        $operator = User::factory()->create();
        $foreign = Project::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $foreign->id)->assertNotFound();

        $this->assertModelExists($foreign);
    }

    public function test_active_run_blocks_changes_to_project_configuration(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => 'testing']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)->assertHasErrors('run')
            ->assertSet('showingProjectForm', false);

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'goal' => $project->goal]);
    }

    public function test_local_project_rejects_a_non_cloudflare_tunnel_url(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Portal')
            ->set('repositoryUrl', 'https://github.com/example/portal')
            ->set('targetMode', 'local')
            ->set('localTunnelUrl', 'https://8.8.8.8/app')
            ->call('saveProject')->assertHasErrors('localTunnelUrl')
            ->assertSee('Direct localhost and other tunnel providers are not supported.');

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_project_selection_rejects_another_operator_project_with_404(): void
    {
        $operator = User::factory()->create();
        $other = Project::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectProject', $other->id)->assertNotFound();
    }

    public function test_run_selection_rejects_another_operator_run_with_404(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $foreign = QaRun::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectRun', $foreign->id)->assertNotFound();
    }

    public function test_starting_run_uses_automatic_check_instructions_and_queues_work_for_an_existing_project(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create(['deployed_sha' => str_repeat('a', 40)]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', [
            'project_id' => $project->id, 'status' => 'queued',
            'automatic' => true, 'advanced' => true, 'guidance' => null,
            'goal' => QaRun::ADVANCED_GOAL, 'expected_behavior' => QaRun::AUTOMATIC_EXPECTED_BEHAVIOR,
            'base_sha' => str_repeat('a', 40),
        ]);
        $run = QaRun::query()->sole();
        Queue::assertPushed(ExecuteQaRun::class, fn (ExecuteQaRun $job): bool => $job->runId === $run->id);
    }

    public function test_project_cannot_queue_a_second_active_run(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => 'testing']);
        Queue::fake();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasErrors('run');

        $this->assertDatabaseCount('qa_runs', 1);
        Queue::assertNothingPushed();
    }

    #[TestWith(['needs_configuration'])]
    #[TestWith(['verification_failed'])]
    #[TestWith(['suggestion_ready'])]
    #[TestWith(['ready_for_review'])]
    #[TestWith(['report_ready'])]
    public function test_finished_attempt_does_not_block_a_new_run(string $status): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => $status]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseCount('qa_runs', 2);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_the_review_can_queue_without_a_model_and_saves_operator_guidance(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        config(['autoqa.model_url' => '', 'autoqa.gemini_api_keys' => [], 'autoqa.senopati_api_key' => null]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertDontSee('Connect a model in Settings to enable code repair proposals.')
            ->set('runGuidance', '  Focus on the mobile pricing page.  ')
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', ['status' => 'queued', 'advanced' => true, 'run_mode' => QaRun::CHECKS_ONLY, 'guidance' => 'Focus on the mobile pricing page.']);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_a_guided_run_keeps_its_test_account_encrypted_and_out_of_guidance_and_component_state(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $email = 'fixture-operator@example.test';
        $password = 'SyntheticFixture#123';
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('runGuidance', '- Email '.$email.' - Password '.$password.' QA scenarios - Compare uppercase and lowercase search results.')
            ->set('reviewDepth', 'extended')
            ->set('allowTestWrites', true)
            ->call('startRun', $email, $password)
            ->assertHasNoErrors()
            ->assertDontSee($email)
            ->assertDontSee($password);

        $run = QaRun::query()->sole();
        $this->assertSame(['email' => $email, 'password' => $password], $run->target_credentials);
        $this->assertStringNotContainsString($password, $run->getRawOriginal('target_credentials'));
        $this->assertArrayNotHasKey('target_credentials', $run->toArray());
        $this->assertSame('QA scenarios - Compare uppercase and lowercase search results.', $run->guidance);
        $this->assertSame('extended', $run->review_depth);
        $this->assertTrue($run->allow_test_writes);
    }

    public function test_a_guided_run_can_use_a_username_and_password_test_account(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $username = 'fixture-operator';
        $password = 'SyntheticFixture#123';
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun', '', $password, [], false, $username)
            ->assertHasNoErrors()
            ->assertDontSee($password);

        $run = QaRun::query()->sole();
        $this->assertSame(['username' => $username, 'password' => $password], $run->target_credentials);
        $this->assertStringNotContainsString($password, $run->getRawOriginal('target_credentials'));
        $this->assertArrayNotHasKey('target_credentials', $run->toArray());
    }

    public function test_a_saved_username_test_account_is_encrypted_and_reused(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        $username = 'fixture-operator';
        $password = 'SyntheticFixture#123';
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('saveWebsiteTestAccount', '', $password, [], false, false, $username)
            ->assertHasNoErrors()
            ->call('startRun', '', '', [], true)
            ->assertHasNoErrors()
            ->assertDontSee($password);

        $saved = $project->fresh();
        $this->assertSame($username, $saved->website_test_account['username']);
        $this->assertStringNotContainsString($password, $saved->getRawOriginal('website_test_account'));

        $run = QaRun::query()->sole();
        $this->assertSame($username, $run->target_credentials['username']);
        $this->assertSame($password, $run->target_credentials['password']);
    }

    public function test_a_guided_run_rejects_incomplete_credentials_and_unscoped_writes(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        Queue::fake([ExecuteQaRun::class]);

        $component = Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun', 'fixture-operator@example.test')->assertHasErrors(['testPassword']);

        $component->call('startRun', '', 'SyntheticFixture#123')->assertHasErrors(['testUsername']);

        $component->set('allowTestWrites', true)
            ->call('startRun')->assertHasErrors(['allowTestWrites']);

        $this->assertDatabaseCount('qa_runs', 0);
        Queue::assertNothingPushed();
    }

    public function test_a_test_account_with_custom_sign_in_fields_can_start_without_guidance(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        Queue::fake([ExecuteQaRun::class]);
        $fields = [['label' => 'Workspace', 'value' => 'fixture-private-workspace']];

        Livewire::actingAs($operator)->test(Dashboard::class)->set('allowTestWrites', true)
            ->call('startRun', 'fixture-operator@example.test', 'SyntheticFixture#123', $fields)->assertHasNoErrors();

        $run = QaRun::query()->sole();
        $this->assertNull($run->guidance);
        $this->assertTrue($run->allow_test_writes);
        $this->assertSame($fields, $run->target_credentials['fields']);
        $this->assertStringNotContainsString($fields[0]['value'], $run->getRawOriginal('target_credentials'));
        Queue::assertPushed(ExecuteQaRun::class);
    }

    public function test_allow_test_writes_persists_across_runs_when_saved_test_account_exists(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create([
            'website_test_account' => ['email' => 'qa@example.test', 'password' => 'SyntheticFixture#123', 'fields' => []],
        ]);
        Queue::fake([ExecuteQaRun::class]);

        $component = Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('allowTestWrites', true)
            ->call('saveRunSetup')
            ->assertHasNoErrors()
            ->call('startRun', '', '', [], true)
            ->assertHasNoErrors()
            ->assertSet('allowTestWrites', true);

        $this->assertTrue($project->fresh()->run_preferences['allow_test_writes']);
        Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertSet('allowTestWrites', true);

        $component->call('removeWebsiteTestAccount')
            ->assertSet('allowTestWrites', false);
        $this->assertFalse($project->fresh()->run_preferences['allow_test_writes']);
    }

    public function test_run_setup_help_is_moved_to_multi_topic_help_tab(): void
    {
        $this->withoutVite();
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();

        $this->actingAs($operator)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(__('qa-workflow.run_help'));

        $this->actingAs($operator)->get(route('dashboard', ['panel' => 'help', 'topic' => 'run-setup']))
            ->assertOk()
            ->assertSee(__('help-center.title'))
            ->assertSee('Getting started')
            ->assertSee('Run setup & modes')
            ->assertSee('Website test accounts & test data')
            ->assertSee('Understanding run results')
            ->assertSee('Changes & pull requests')
            ->assertSee('GitHub App & permissions')
            ->assertSee('Models, themes & settings')
            ->assertSee('Troubleshooting');
    }

    public function test_an_operator_can_queue_with_their_api_when_the_local_model_is_not_configured(): void
    {
        $operator = User::factory()->create([
            'model_provider' => 'openai', 'model_name' => 'test-model', 'model_api_key' => 'owner-key',
        ]);
        Project::factory()->for($operator)->create();
        config(['autoqa.model_url' => '', 'autoqa.gemini_api_keys' => [], 'autoqa.senopati_api_key' => null]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseCount('qa_runs', 1);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_cancel_records_operator_owned_run_as_cancelled(): void
    {
        $this->freezeTime();
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'testing', 'target_credentials' => [
            'email' => 'fixture-operator@example.test', 'password' => 'SyntheticFixture#123',
        ]]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $run->id)->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', [
            'id' => $run->id, 'status' => 'cancelled', 'target_credentials' => null, 'finished_at' => now()->toDateTimeString(),
        ]);
    }

    public function test_cancel_rejects_another_operator_run_without_mutation(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $foreign = QaRun::factory()->create(['status' => 'testing']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $foreign->id)->assertNotFound();

        $this->assertDatabaseHas('qa_runs', ['id' => $foreign->id, 'status' => 'testing', 'finished_at' => null]);
    }

    public function test_cancel_does_not_change_completed_run_result(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'completed']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $run->id)->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', ['id' => $run->id, 'status' => 'completed']);
    }

    public function test_project_text_is_escaped_when_rendered(): void
    {
        $operator = User::factory()->create();
        $unsafe = '<script>alert("project")</script>';
        Project::factory()->for($operator)->create(['name' => $unsafe, 'goal' => $unsafe, 'expected_behavior' => $unsafe]);

        $response = $this->actingAs($operator)->get('/dashboard');

        $response->assertOk()->assertSee($unsafe)->assertDontSee($unsafe, false);
    }
}
