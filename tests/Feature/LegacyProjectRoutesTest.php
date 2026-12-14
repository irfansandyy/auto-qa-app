<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Old bookmarks used numeric project and run IDs (/projects/12/runs/34).
 * They must keep working by redirecting to the slug-based workspace URLs.
 */
class LegacyProjectRoutesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_numeric_project_url_without_run_redirects_to_slug_url_for_every_section(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();

        foreach (['runs', 'rules', 'files', 'changes', 'git', 'pull-requests'] as $section) {
            $this->actingAs($owner)->get('/projects/'.$project->id.'/'.$section)
                ->assertRedirect(route('projects.workspace', [$project, $section]));
        }
    }

    public function test_run_query_parameter_is_converted_to_public_run_reference(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        QaRun::factory()->for($project)->create();
        $run = QaRun::factory()->for($project)->create();

        $this->actingAs($owner)->get('/projects/'.$project->id.'/changes?run='.$run->id)
            ->assertRedirect(route('projects.workspace', [$project, 'changes', 'run-2']));
    }

    public function test_extra_query_parameters_are_kept(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();

        $this->actingAs($owner)->get('/projects/'.$project->id.'/rules?tab=advanced')
            ->assertRedirect(route('projects.workspace', [$project, 'rules', 'tab' => 'advanced']));
    }

    public function test_run_is_only_accepted_for_runs_and_changes_sections(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        $run = QaRun::factory()->for($project)->create();

        foreach (['rules', 'files', 'git', 'pull-requests'] as $section) {
            $this->actingAs($owner)->get('/projects/'.$project->id.'/'.$section.'/'.$run->id)->assertNotFound();
        }
    }

    public function test_run_from_another_project_is_not_found(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        $otherProjectRun = QaRun::factory()->for(Project::factory()->for($owner))->create();

        $this->actingAs($owner)->get('/projects/'.$project->id.'/runs/'.$otherProjectRun->id)->assertNotFound();
        $this->actingAs($owner)->get('/projects/'.$project->id.'/runs?run='.$otherProjectRun->id)->assertNotFound();
    }

    public function test_unknown_section_does_not_match_legacy_route(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();

        $this->actingAs($owner)->get('/projects/'.$project->id.'/settings')->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $project = Project::factory()->create();

        $this->get('/projects/'.$project->id.'/runs')->assertRedirect(route('login'));
    }
}
