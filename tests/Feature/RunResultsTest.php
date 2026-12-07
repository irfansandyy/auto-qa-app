<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RunResultsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_run_results_display_evidence_and_patch_status_without_raw_payloads(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create([
            'status' => 'suggestion_ready',
            'report' => [
                'summary' => 'A repair was prepared for the checkout page.',
                'diagnosis' => 'Render the total when the basket is empty.',
                'project_memory' => ['revisited_pages' => 1],
                'audit' => [
                    'sectors' => ['security' => ['status' => 'reviewed', 'checks' => [], 'findings_count' => 1]],
                    'repository' => ['kev_status' => 'reviewed', 'kev_matches' => 1],
                ],
                'internal' => 'raw-report-should-stay-private',
            ],
            'patch_files' => ['app/Checkout.php' => 'raw-patch-should-stay-private', 'tests/Feature/CheckoutTest.php' => 'Test body'],
            'verification' => [
                'passed' => false,
                'baseline_suite' => true,
                'baseline_regression_assertion' => false,
                'checks' => ['baseline_suite' => ['tests' => 3], 'baseline_regression_assertion' => ['message' => 'runner-log-should-stay-private']],
            ],
        ]);
        $run->steps()->create([
            'sequence' => 1, 'kind' => 'observe', 'summary' => 'Opened the checkout page.',
            'data' => ['preview_artifact' => 'browser-checkout.png', 'debug' => 'raw-step-should-stay-private'],
        ]);
        $run->findings()->create([
            'title' => 'Dependency advisory', 'severity' => 'medium', 'status' => 'observed',
            'expected' => 'Dependencies use supported versions.', 'actual' => 'The installed version is affected.',
            'evidence' => [
                'package' => 'example/package', 'version' => '1.2.0', 'fixed_versions' => ['1.3.0'], 'cves' => ['CVE-2026-12345'],
                'kev_cves' => ['CVE-2026-12345'],
                'advisory_url' => 'https://packagist.org/security-advisories/PKSA-abcd-efgh',
                'debug' => 'raw-finding-should-stay-private',
            ],
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('A repair was prepared for the checkout page.')
            ->assertSee('Opened the checkout page.')
            ->assertSee(route('runs.evidence', [$run, 'browser-checkout.png']))
            ->assertSee('Revisited 1 page with a previously recorded issue.')
            ->assertSee('Render the total when the basket is empty.')
            ->assertSee('2 files changed')
            ->assertSee('app/Checkout.php')
            ->assertSee('Existing tests on original code')
            ->assertSee('3 tests')
            ->assertSee('Did not pass')
            ->assertSee('No result')
            ->assertSee('example/package 1.2.0')
            ->assertSee('1.3.0')
            ->assertSee('CVE-2026-12345')
            ->assertSee('Listed by CISA')
            ->assertSee('1 CVE appears in the known exploited vulnerabilities catalog.')
            ->assertSee('href="https://packagist.org/security-advisories/PKSA-abcd-efgh"', false)
            ->assertDontSee('raw-report-should-stay-private')
            ->assertDontSee('raw-patch-should-stay-private')
            ->assertDontSee('runner-log-should-stay-private')
            ->assertDontSee('raw-step-should-stay-private')
            ->assertDontSee('raw-finding-should-stay-private');
    }

    public function test_run_links_to_a_pull_request_with_github_auto_merge_requested(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['repository_url' => 'https://github.com/example/workspace']);
        QaRun::factory()->for($project)->create([
            'status' => 'ready_for_review', 'pr_url' => 'https://github.com/example/workspace/pull/12',
            'report' => ['publication_state' => 'auto_merge_enabled', 'patch_repository' => $project->repository_url],
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('GitHub auto-merge requested')
            ->assertSee('Review pull request')
            ->assertSee(route('dashboard', ['project' => $project->id, 'panel' => 'pull-requests', 'pull' => 12]))
            ->assertDontSee('Draft pull request ready');
    }
}
