<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Services\ProjectQaMemory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProjectQaMemoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unguided_memory_keeps_same_project_regressions_until_a_later_success(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://example.test']);
        $other = Project::factory()->create(['website_url' => $project->website_url]);
        $this->recordFailure($other, 'https://example.test/other-project');
        $this->recordFailure($project, 'https://example.test/recovered');
        $this->recordFailure($project, 'https://example.test/recheck');
        $this->recordFailure($project, 'https://example.test/account?token=embedded-secret');
        $this->recordFailure($project, 'https://old-instance.test/old-target');
        $this->recordFailure($project, 'https://example.test/intermittent-proxy', status: 503);
        $this->recordFailure($project, 'https://example.test/form', method: 'POST');
        QaRun::factory()->for($project)->create(['automatic' => true, 'status' => 'completed', 'finished_at' => now(),
            'report' => ['checked_pages' => ['https://example.test/recovered']]]);
        $run = QaRun::factory()->for($project)->create(['automatic' => true]);

        $memory = app(ProjectQaMemory::class);

        $this->assertSame(['https://example.test/recheck' => true], $memory->regressionPages($run));
        $this->assertSame([], $memory->regressionPages($run->fill(['guidance' => 'Focus on search'])));
    }

    public function test_diagnosis_context_keeps_only_current_ordinary_failure_metadata_and_authorized_candidate_paths(): void
    {
        $project = Project::factory()->create(['website_url' => 'https://example.test', 'repository_url' => 'https://github.com/example/app']);
        $other = Project::factory()->create(['website_url' => $project->website_url, 'repository_url' => $project->repository_url]);
        $page = 'https://example.test/stories';
        $source = 'app/Http/Controllers/StoryController.php';
        $otherSource = 'app/OtherProject.php';
        $oldSource = 'app/OldRepository.php';
        $this->recordFailure($other, $page, repository: $project->repository_url, paths: [$otherSource]);
        $this->recordFailure($project, 'https://example.test/another-page', repository: $project->repository_url, paths: [$otherSource]);
        $this->recordFailure($project, $page, status: 500, repository: 'https://github.com/Example/App.git',
            paths: [$source, 'app/Removed.php', 'tests/Feature/PreviousTest.php', 'app/unsafe name.php']);
        $this->recordFailure($project, $page, repository: 'https://github.com/example/old-app', paths: [$oldSource]);
        $run = QaRun::factory()->for($project)->create(['automatic' => true, 'report' => ['failure' => [
            'method' => 'GET', 'document_status' => 500, 'url' => $page,
        ]]]);

        $context = app(ProjectQaMemory::class)->diagnosisContext($run, [$source, $oldSource, $otherSource,
            'tests/Feature/PreviousTest.php', 'app/unsafe name.php']);

        $this->assertSame(['prior_observations' => 2, 'prior_response_codes' => [404, 500], 'related_source_files' => [$source]], $context);
    }

    /** @param list<string> $paths */
    private function recordFailure(Project $project, string $url, int $status = 404, string $method = 'GET', ?string $repository = null, array $paths = []): void
    {
        $run = QaRun::factory()->for($project)->create(['automatic' => true, 'status' => 'report_ready', 'finished_at' => now(),
            'report' => ['failure' => ['method' => $method, 'url' => $url, 'document_status' => $status], 'patch_repository' => $repository]]);
        if ($paths !== []) {
            $run->steps()->create(['sequence' => 1, 'kind' => 'diagnosis', 'summary' => 'Private prior diagnosis description',
                'data' => ['files' => $paths]]);
        }
    }
}
