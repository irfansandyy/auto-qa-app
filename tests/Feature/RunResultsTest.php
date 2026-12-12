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

    public function test_guided_report_keeps_observations_and_unfinished_scenarios_visible(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        QaRun::factory()->for($project)->create([
            'automatic' => true,
            'advanced' => true,
            'status' => 'report_ready',
            'run_mode' => 'check_and_fix',
            'guidance' => 'Check the task dashboard.',
            'report' => [
                'message' => 'advanced_complete',
                'summary' => 'The signed-in dashboard showed the wrong date order.',
                'guided_scenarios' => [
                    ['title' => 'Sign in', 'status' => 'passed', 'observed' => 'The dashboard opened.'],
                    ['title' => 'Sort by date', 'status' => 'failed', 'expected' => 'Earlier due dates appear first.', 'observed' => 'January 2027 appeared before December 2026.', 'debug' => 'private-scenario-payload'],
                    ['title' => 'Update progress', 'status' => 'not_tested', 'observed' => 'The step limit was reached.'],
                ],
                'guided_budget' => ['steps' => 40, 'limit' => 40, 'rules_considered' => 6, 'exhausted' => true],
                'repair_outcome' => ['code' => 'unverified_revision', 'detail' => 'The configured commit does not match the observed deployment.'],
            ],
        ]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('The signed-in dashboard showed the wrong date order.')
            ->assertSee('Guided scenarios')
            ->assertSee('The dashboard opened.')
            ->assertSee('Earlier due dates appear first.')
            ->assertSee('January 2027 appeared before December 2026.')
            ->assertSee('Not tested')
            ->assertSee('40 of 40 guided steps used.')
            ->assertSee('6 reference rules consulted.')
            ->assertSee('The configured commit does not match the observed deployment.')
            ->assertDontSee('private-scenario-payload');
    }

    public function test_legacy_public_sampling_report_discloses_coverage_and_masks_pasted_test_credentials(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        QaRun::factory()->for($project)->create([
            'automatic' => true,
            'advanced' => true,
            'status' => 'report_ready',
            'run_mode' => 'check_and_fix',
            'guidance' => '- Email temporary@example.test - Password private-placeholder! QA scenarios - Compare task search results.',
            'report' => [
                'message' => 'advanced_complete',
                'summary' => 'The review has finished. See the findings and the coverage for each check.',
                'checked_pages' => ['https://demo.example.test/register', 'https://demo.example.test/login'],
                'source_reference' => ['origin' => 'github_latest'],
            ],
        ]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('This run sampled 2 public pages and ended before sign-in.')
            ->assertSee('0 findings recorded')
            ->assertSee('Publishing a verified repair requires the deployed commit SHA or the X-AutoQA-Commit response header.')
            ->assertSee('Compare task search results.')
            ->assertDontSee('temporary@example.test')
            ->assertDontSee('private-placeholder!')
            ->assertDontSee('The review has finished. See the findings and the coverage for each check.');
    }

    public function test_run_repair_summary_renders_markdown_diagnosis_and_collapsible_sections(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create([
            'status' => 'suggestion_ready',
            'report' => [
                'summary' => 'Verified **all** fixes across `/dashboard` and `/login`.',
                'diagnosis' => 'Completed repairs: 1. **Dashboard JS (`public/dashboard.js`)**: - Normalized `applyFilters()`. 2. **CSS (`public/dashboard.css`)**: - Fixed contrast.',
                'audit' => [
                    'sectors' => ['ui' => ['status' => 'reviewed', 'checks' => [], 'findings_count' => 1]],
                ],
            ],
            'patch_files' => ['public/dashboard.js' => 'console.log(1);'],
        ]);
        $run->steps()->create([
            'sequence' => 1,
            'kind' => 'observe',
            'summary' => 'Checked dashboard.',
            'data' => [],
        ]);
        $run->findings()->create([
            'title' => 'Search filter is case-sensitive',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'Case-insensitive matching.',
            'actual' => 'Missed uppercase titles.',
            'evidence' => ['sector' => 'ui'],
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Collapse all sections')
            ->assertSee('data-run-section="report-summary"', false)
            ->assertSee('data-run-section="repair-summary"', false)
            ->assertSee('data-run-section="sector-coverage"', false)
            ->assertSee('data-run-section="findings"', false)
            ->assertSee('data-run-section="timeline"', false)
            ->assertSee('Verified <strong>all</strong> fixes across <code>/dashboard</code> and <code>/login</code>.', false)
            ->assertSee('<strong>Dashboard JS (<code>public/dashboard.js</code>)</strong>', false)
            ->assertSee('<ul><li>Normalized <code>applyFilters()</code>.</li></ul>', false)
            ->assertSee('<ol start="2"><li><strong>CSS (<code>public/dashboard.css</code>)</strong>:</li></ol>', false)
            ->assertDontSee('**Dashboard JS');
    }

    public function test_sandbox_verification_results_use_collapsible_section_and_draft_pr_banner_appears_at_top(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create([
            'repository_url' => 'https://github.com/example/workspace',
        ]);
        $patchFiles = ['public/dashboard.js' => 'console.log(1);'];
        $finalDigest = hash('sha256', json_encode($patchFiles, JSON_THROW_ON_ERROR));

        QaRun::factory()->for($project)->create([
            'status' => 'ready_for_review',
            'pr_url' => 'https://github.com/example/workspace/pull/7',
            'patch_files' => $patchFiles,
            'verification' => [
                'status' => 'sandbox_passed',
                'sandbox_verified' => true,
                'message' => 'All 2 interactive sandbox check(s) passed against the final proposed repair.',
                'sandbox_checks' => [
                    ['command' => 'composer audit', 'ok' => false, 'digest' => 'old-digest', 'summary' => '| Reported at | 2026-11-04T10:45:07+00:00 | | +--------+--------+'],
                    ['command' => 'vendor/bin/phpunit', 'ok' => true, 'digest' => $finalDigest, 'summary' => 'OK (8 tests, 101 assertions)'],
                    ['command' => 'node --check public/dashboard.js', 'ok' => true, 'digest' => $finalDigest, 'summary' => 'exit 0'],
                ],
            ],
            'report' => [
                'publication_state' => 'draft',
                'patch_repository' => $project->repository_url,
                'diagnosis' => '1. **Dashboard JS**: - Fixed filter.',
            ],
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('data-run-section="verification-results"', false)
            ->assertSee('All 2 interactive sandbox check(s) passed against the final proposed repair.')
            ->assertSee('vendor/bin/phpunit')
            ->assertSee('OK (8 tests, 101 assertions)')
            ->assertSee('node --check public/dashboard.js')
            ->assertSee('Earlier pre-fix check (1)')
            ->assertDontSee('+--------+--------+')
            ->assertDontSee('Verification did not establish that the repair was ready to publish.')
            ->assertDontSee('No result')
            ->assertSeeInOrder([
                'Draft pull request ready',
                'Repair summary',
                'Verification results',
            ]);
    }

    public function test_merged_pull_request_hides_draft_banner_and_source_revision_appears_before_rule_sections(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create([
            'repository_url' => 'https://github.com/example/workspace',
        ]);
        QaRun::factory()->for($project)->create([
            'status' => 'ready_for_review',
            'pr_url' => 'https://github.com/example/workspace/pull/8',
            'report' => [
                'publication_state' => 'merged',
                'patch_repository' => $project->repository_url,
                'source_reference' => ['sha' => str_repeat('a', 40), 'branch' => 'main', 'origin' => 'github_latest'],
                'rule_results' => [
                    ['id' => 'SEC-001', 'version' => '1.0', 'title' => 'Security headers', 'status' => 'passed', 'evidence' => [], 'finding_ids' => []],
                ],
                'rule_guide' => [
                    ['id' => 'UI-001', 'title' => 'Contrast check'],
                ],
            ],
        ]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertDontSee('Draft pull request ready')
            ->assertDontSee('Review draft PR')
            ->assertSeeInOrder([
                'Source revision',
                'Rule results and evidence',
                'Reference rules for this run',
            ]);
    }
}
