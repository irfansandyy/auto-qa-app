<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectQaMemoryEntry;
use App\Models\QaRun;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\NativeRepair;
use App\Services\ProjectQaMemory;
use App\Services\QaAgent;
use App\Services\RepairSandbox;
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

    public function test_record_run_and_commit_aware_context_group_same_commit_outcomes_and_fold_surface_pages(): void
    {
        $sha = str_repeat('a', 40);
        $project = Project::factory()->create(['website_url' => 'https://example.test', 'deployed_sha' => strtoupper($sha)]);
        $memory = app(ProjectQaMemory::class);

        QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'completed',
            'finished_at' => now(),
            'base_sha' => $sha,
            'report' => [
                'guided_budget' => [
                    'surface_pages' => [
                        'https://example.test/healthy',
                        'https://example.test/unvisited-surface',
                        'https://evil.test/off-origin',
                    ],
                ],
            ],
        ]);

        $guidedRun = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'review_depth' => 'standard',
            'status' => 'ready_for_review',
            'finished_at' => now(),
            'base_sha' => strtoupper($sha),
            'pr_url' => 'https://github.com/example/app/pull/42',
            'patch_files' => ['app/Http/Controllers/CheckoutController.php' => '<?php // patched'],
            'report' => [
                'checked_pages' => ['https://example.test/healthy', 'https://example.test/broken-page'],
                'guided_budget' => [
                    'surface_pages' => ['https://example.test/healthy', 'https://example.test/surface-ok'],
                ],
                'guided_scenarios' => [
                    ['title' => 'Checkout passes with valid items', 'status' => 'passed', 'sector' => 'ux', 'url' => 'https://example.test/healthy'],
                    ['title' => 'Export invoice PDF', 'status' => 'not_tested', 'sector' => 'backend', 'url' => 'https://example.test/invoices'],
                    ['title' => 'Filter history by date', 'status' => 'failed', 'sector' => 'ux', 'url' => 'https://example.test/history', 'observed' => 'Date filter reset on submit.'],
                ],
                'proposal_targets' => [],
                'diagnosis' => 'Null guard added for empty cart total.',
            ],
        ]);

        $fixedWithPr = $guidedRun->findings()->create([
            'title' => 'Checkout crashes with empty cart',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Show empty state',
            'actual' => 'Returned HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'https://example.test/broken-page'],
        ]);
        $diagnosedOnly = $guidedRun->findings()->create([
            'title' => 'Missing alt text on hero badge',
            'severity' => 'low',
            'status' => 'observed',
            'expected' => 'Alt attribute present',
            'actual' => '1 image missing alt',
            'evidence' => ['sector' => 'ux', 'code' => 'missing_image_alt', 'url' => 'https://example.test/broken-page'],
        ]);

        $guidedRun->update([
            'report' => [
                ...$guidedRun->report,
                'verified_findings' => [$fixedWithPr->id],
                'proposal_targets' => [$fixedWithPr->id],
            ],
        ]);

        $memory->recordRun($guidedRun->fresh());

        $verifiedOnlyRun = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'ready_to_publish',
            'finished_at' => now(),
            'base_sha' => $sha,
            'pr_url' => null,
            'patch_files' => ['resources/css/app.css' => '/* fixed */'],
        ]);
        $fixedVerifiedOnly = $verifiedOnlyRun->findings()->create([
            'title' => 'Mobile overflow on pricing table',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'No overflow',
            'actual' => '180 px overflow',
            'evidence' => ['sector' => 'ui', 'code' => 'horizontal_overflow', 'url' => 'https://example.test/pricing'],
        ]);
        $verifiedOnlyRun->update(['report' => ['verified_findings' => [$fixedVerifiedOnly->id]]]);
        $memory->recordRun($verifiedOnlyRun->fresh());

        $automaticOnlyDiagRun = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'report_ready',
            'finished_at' => now(),
            'base_sha' => $sha,
            'patch_files' => null,
            'report' => ['checked_pages' => ['https://example.test/faq']],
        ]);
        $automaticOnlyDiagRun->findings()->create([
            'title' => 'Slow response on reports',
            'severity' => 'medium',
            'status' => 'recommendation',
            'expected' => '< 800 ms',
            'actual' => '1400 ms response',
            'evidence' => ['sector' => 'performance', 'code' => 'response_start_ms', 'url' => 'https://example.test/reports'],
        ]);
        $memory->recordRun($automaticOnlyDiagRun->fresh());

        $nextRun = QaRun::factory()->for($project)->create(['base_sha' => $sha]);
        $context = $memory->commitAwareContext($nextRun);

        $this->assertSame($sha, $context['current_commit_sha']);
        $this->assertFalse($context['commit_changed']);
        $this->assertSame([], $context['prior_commit_shas']);
        $this->assertSame(ProjectQaMemory::LOGIN_EXEMPTION_NOTICE, $context['login_exemption']);

        $passedUrls = array_values(array_filter(array_column($context['already_passed_this_commit'], 'url')));
        $this->assertContains('https://example.test/healthy', $passedUrls);
        $this->assertContains('https://example.test/surface-ok', $passedUrls);
        $this->assertContains('https://example.test/faq', $passedUrls);
        $this->assertNotContains('https://example.test/broken-page', $passedUrls);
        $this->assertContains('Checkout passes with valid items', array_column($context['already_passed_this_commit'], 'title'));

        $fixedByTitle = collect($context['already_fixed_this_commit'])->keyBy('title');
        $this->assertSame('pr_opened', $fixedByTitle['Checkout crashes with empty cart']['repair_status']);
        $this->assertSame('https://github.com/example/app/pull/42', $fixedByTitle['Checkout crashes with empty cart']['pr_url']);
        $this->assertSame('verified', $fixedByTitle['Mobile overflow on pricing table']['repair_status']);
        $this->assertNull($fixedByTitle['Mobile overflow on pricing table']['pr_url']);

        $diagnosedByTitle = collect($context['already_diagnosed_this_commit'])->keyBy('title');
        $this->assertSame('proposed', $diagnosedByTitle['Missing alt text on hero badge']['repair_status']);
        $this->assertSame('none', $diagnosedByTitle['Slow response on reports']['repair_status']);

        $yetTitles = array_column($context['yet_to_be_tested'], 'title');
        $this->assertContains('Export invoice PDF', $yetTitles);
        $this->assertContains('Filter history by date', $yetTitles);
        $this->assertContains('https://example.test/unvisited-surface', $yetTitles);
        $this->assertNotContains('https://example.test/healthy', $yetTitles);
        $this->assertNotContains('https://evil.test/off-origin', $yetTitles);
        $this->assertSame([], $context['needs_recheck_for_new_commit']);
    }

    public function test_commit_sha_change_moves_prior_results_into_needs_recheck_and_preserves_not_tested(): void
    {
        $sha1 = str_repeat('a', 40);
        $sha2 = str_repeat('b', 40);
        $project = Project::factory()->create(['website_url' => 'https://example.test', 'deployed_sha' => $sha1]);
        $memory = app(ProjectQaMemory::class);

        $priorRun = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'ready_for_review',
            'finished_at' => now(),
            'base_sha' => $sha1,
            'pr_url' => 'https://github.com/example/app/pull/7',
            'report' => [
                'checked_pages' => ['https://example.test/home'],
                'guided_scenarios' => [
                    ['title' => 'Untested billing flow', 'status' => 'not_tested', 'sector' => 'ux', 'url' => 'https://example.test/billing'],
                    ['title' => 'Search filter scenario', 'status' => 'failed', 'sector' => 'ux', 'url' => 'https://example.test/search', 'observed' => 'Empty results'],
                ],
                'diagnosis' => 'Fixed broken route handler.',
            ],
        ]);
        $fixed = $priorRun->findings()->create([
            'title' => 'Old commit 500 error',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'HTTP 200',
            'actual' => 'HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'https://example.test/orders'],
        ]);
        $diagnosed = $priorRun->findings()->create([
            'title' => 'Low contrast badge',
            'severity' => 'low',
            'status' => 'observed',
            'expected' => '4.5:1 contrast',
            'actual' => '2.1:1 contrast',
            'evidence' => ['sector' => 'ui', 'code' => 'low_contrast_sample', 'url' => 'https://example.test/badges'],
        ]);
        $priorRun->update(['report' => [...$priorRun->report, 'verified_findings' => [$fixed->id]]]);
        $memory->recordRun($priorRun->fresh());

        $newCommitRun = QaRun::factory()->for($project)->create(['base_sha' => $sha2]);
        $context = $memory->commitAwareContext($newCommitRun, $sha2);

        $this->assertSame($sha2, $context['current_commit_sha']);
        $this->assertTrue($context['commit_changed']);
        $this->assertSame([$sha1], $context['prior_commit_shas']);
        $this->assertSame([], $context['already_passed_this_commit']);
        $this->assertSame([], $context['already_diagnosed_this_commit']);
        $this->assertSame([], $context['already_fixed_this_commit']);

        $recheckByTitle = collect($context['needs_recheck_for_new_commit'])->keyBy('title');
        $this->assertArrayHasKey('https://example.test/home', $recheckByTitle);
        $this->assertSame('passed', $recheckByTitle['https://example.test/home']['prior_outcome']);
        $this->assertSame($sha1, $recheckByTitle['https://example.test/home']['prior_commit_sha']);

        $this->assertArrayHasKey('Old commit 500 error', $recheckByTitle);
        $this->assertSame('fixed', $recheckByTitle['Old commit 500 error']['prior_outcome']);
        $this->assertSame('pr_opened', $recheckByTitle['Old commit 500 error']['repair_status']);
        $this->assertSame('Fixed broken route handler.', $recheckByTitle['Old commit 500 error']['diagnosis_summary']);

        $this->assertArrayHasKey('Low contrast badge', $recheckByTitle);
        $this->assertSame('diagnosed', $recheckByTitle['Low contrast badge']['prior_outcome']);
        $this->assertSame('none', $recheckByTitle['Low contrast badge']['repair_status']);

        $this->assertArrayHasKey('Search filter scenario', $recheckByTitle);
        $this->assertSame('failed', $recheckByTitle['Search filter scenario']['prior_outcome']);

        $yetTitles = array_column($context['yet_to_be_tested'], 'title');
        $this->assertSame(['Untested billing flow'], $yetTitles);
    }

    public function test_mandatory_login_exemption_never_stores_login_as_passed_and_guided_review_always_executes_login(): void
    {
        $sha = str_repeat('c', 40);
        $project = Project::factory()->create(['website_url' => 'https://demo.example.test/login', 'deployed_sha' => $sha]);
        $memory = app(ProjectQaMemory::class);

        $run1 = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'completed',
            'finished_at' => now(),
            'base_sha' => $sha,
            'report' => [
                'checked_pages' => ['https://demo.example.test/dashboard'],
                'guided_scenarios' => [
                    ['title' => 'Sign in with the test account', 'status' => 'passed', 'sector' => 'ux'],
                    ['title' => 'Sign-in flow for workspace', 'status' => 'passed', 'sector' => 'ux'],
                    ['title' => 'Log in as fixture user', 'status' => 'passed', 'sector' => 'ux'],
                    ['title' => 'Masuk ke aplikasi', 'status' => 'passed', 'sector' => 'ux'],
                    ['title' => 'Authenticate test session', 'status' => 'passed', 'sector' => 'ux'],
                    ['title' => 'Dashboard widgets load cleanly', 'status' => 'passed', 'sector' => 'ui', 'url' => 'https://demo.example.test/dashboard'],
                ],
            ],
        ]);
        $memory->recordRun($run1);

        $storedTitles = $project->qaMemories()->pluck('title')->all();
        $this->assertNotContains('Sign in with the test account', $storedTitles);
        $this->assertNotContains('Sign-in flow for workspace', $storedTitles);
        $this->assertNotContains('Log in as fixture user', $storedTitles);
        $this->assertNotContains('Masuk ke aplikasi', $storedTitles);
        $this->assertNotContains('Authenticate test session', $storedTitles);
        $this->assertContains('Dashboard widgets load cleanly', $storedTitles);

        // Even if a legacy/manual login row exists in DB, commitAwareContext excludes it.
        ProjectQaMemoryEntry::query()->create([
            'project_id' => $project->id,
            'qa_run_id' => $run1->id,
            'commit_sha' => $sha,
            'kind' => 'flow',
            'scope_key' => 'flow:manual-login',
            'title' => 'Sign in with the test account',
            'outcome' => 'passed',
        ]);

        $credentials = ['email' => 'qa@example.test', 'password' => 'fixture-secret-93!'];
        $run2 = QaRun::factory()->for($project)->create([
            'base_sha' => $sha,
            'qa_sectors' => ['ui', 'ux'],
            'target_credentials' => $credentials,
        ]);

        $form = ['url' => $project->website_url, 'elements' => [
            ['id' => 'e1-1', 'tag' => 'input', 'type' => 'email', 'label' => 'Email'],
            ['id' => 'e1-2', 'tag' => 'input', 'type' => 'password', 'label' => 'Password'],
            ['id' => 'e1-3', 'tag' => 'button', 'type' => 'submit', 'label' => 'Sign in'],
        ]];
        $dashboard = ['url' => 'https://demo.example.test/dashboard', 'source_sha' => $sha,
            'document_status' => 200, 'text' => 'Welcome dashboard', 'elements' => []];

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('startGuided')->once()->andReturn(['session_id' => 'guided-2', 'snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-2', ['tool' => 'fill', 'id' => 'e1-1', 'value' => $credentials['email'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-2', ['tool' => 'fill', 'id' => 'e1-2', 'value' => $credentials['password'], 'sensitive' => true])
            ->andReturn(['snapshot' => $form]);
        $browser->shouldReceive('act')->once()->ordered()->with('guided-2', ['tool' => 'click', 'id' => 'e1-3'])
            ->andReturn(['snapshot' => $dashboard, 'accessibility' => 'heading Welcome']);
        $browser->shouldReceive('guidedEvents')->once()->with('guided-2')->andReturn([]);
        $browser->shouldReceive('close')->once()->with('guided-2')->andReturn(['artifacts' => []]);

        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('toolTurn')->once()->andReturnUsing(function (string $system, string $initial) use ($credentials): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $passedTitles = array_column($decoded['project_memory']['already_passed_this_commit'], 'title');
            $this->assertContains('Dashboard widgets load cleanly', $passedTitles);
            $this->assertNotContains('Sign in with the test account', $passedTitles);
            $this->assertSame(ProjectQaMemory::LOGIN_EXEMPTION_NOTICE, $decoded['project_memory']['login_exemption']);
            $this->assertStringContainsString('already_passed_this_commit', $system);
            $this->assertStringContainsString('needs_recheck_for_new_commit', $system);
            $this->assertStringContainsString('NEVER skip or assume authentication/test-account sign-in', $system);
            foreach ($credentials as $secret) {
                $this->assertStringNotContainsString($secret, $initial);
            }

            return ['assistant' => 'done', 'calls' => [['name' => 'finish_qa', 'arguments' => ['summary' => 'Verified remaining areas after fresh sign-in.']]]];
        });

        $result = app(GuidedBrowserReview::class)->review($run2, fn () => null, fn () => null);
        $this->assertSame('Verified remaining areas after fresh sign-in.', $result['summary']);
    }

    public function test_same_origin_url_normalization_project_isolation_and_secret_redaction_are_enforced(): void
    {
        $sha = str_repeat('d', 40);
        $secret = 'super-secret-password-99!';
        $email = 'secret-tester@example.test';
        $project = Project::factory()->create(['website_url' => 'https://example.test', 'deployed_sha' => $sha]);
        $otherProject = Project::factory()->create(['website_url' => 'https://example.test', 'deployed_sha' => $sha]);
        $memory = app(ProjectQaMemory::class);

        $otherRun = QaRun::factory()->for($otherProject)->create([
            'automatic' => true,
            'status' => 'completed',
            'finished_at' => now(),
            'base_sha' => $sha,
            'report' => ['checked_pages' => ['https://example.test/other-project-only']],
        ]);
        $memory->recordRun($otherRun);

        $longDiagnosis = 'Root cause involves '.$email.' and token '.$secret.' '.str_repeat('detail ', 80);
        $run = QaRun::factory()->for($project)->create([
            'automatic' => true,
            'status' => 'report_ready',
            'finished_at' => now(),
            'base_sha' => $sha,
            'target_credentials' => ['email' => $email, 'password' => $secret],
            'report' => [
                'checked_pages' => [
                    'https://EXAMPLE.test:443/normalized-path',
                    'https://example.test/account?token='.$secret,
                    'https://other-origin.test/evil',
                ],
                'diagnosis' => $longDiagnosis,
            ],
        ]);
        $run->findings()->create([
            'title' => 'Failure involving '.$email,
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Works without exposing credentials',
            'actual' => 'Leaked '.$secret,
            'evidence' => [
                'sector' => 'backend',
                'rule' => 'backend.page-http-response',
                'url' => 'https://example.test/reset?token='.$secret,
            ],
        ]);

        $memory->recordRun($run->fresh(), [$secret, $email]);

        // Manually inject an off-origin entry directly to verify commitAwareContext filtering too.
        ProjectQaMemoryEntry::query()->create([
            'project_id' => $project->id,
            'commit_sha' => $sha,
            'kind' => 'page',
            'scope_key' => 'page:off-origin',
            'title' => 'https://attacker.test/steal',
            'url' => 'https://attacker.test/steal',
            'outcome' => 'passed',
        ]);

        $nextRun = QaRun::factory()->for($project)->create(['base_sha' => $sha]);
        $context = $memory->commitAwareContext($nextRun);
        $encoded = json_encode($context, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($secret, $encoded);
        $this->assertStringNotContainsString($email, $encoded);
        $this->assertStringNotContainsString('other-project-only', $encoded);
        $this->assertStringNotContainsString('attacker.test', $encoded);
        $this->assertStringNotContainsString('other-origin.test', $encoded);
        $this->assertStringNotContainsString('?token=', $encoded);

        $this->assertSame(['https://example.test/normalized-path'], array_column($context['already_passed_this_commit'], 'url'));
        $diagnosed = $context['already_diagnosed_this_commit'][0];
        $this->assertNull($diagnosed['url']);
        $this->assertLessThanOrEqual(400, mb_strlen($diagnosed['diagnosis_summary']));
    }

    public function test_qa_agent_records_run_and_prioritizes_automatic_links_by_commit_memory(): void
    {
        config()->set('autoqa.max_steps', 3);
        config()->set('autoqa.local_targets', ['http://127.0.0.1:8080']);

        $sha1 = str_repeat('e', 40);
        $sha2 = str_repeat('f', 40);
        $home = 'http://127.0.0.1:8080';
        $alreadyOk = $home.'/already-ok';
        $untested = $home.'/untested';
        $priorIssue = $home.'/prior-issue';

        $project = Project::factory()->local()->create(['repository_url' => null, 'website_url' => $home, 'deployed_sha' => $sha1]);

        $run1 = QaRun::factory()->for($project)->create(['automatic' => true, 'base_sha' => $sha1]);
        $homeSnap1 = ['url' => $home, 'document_status' => 200, 'source_sha' => $sha1, 'elements' => [
            ['tag' => 'a', 'text' => 'Already OK', 'read_only_url' => $alreadyOk],
        ]];
        $okSnap = ['url' => $alreadyOk, 'document_status' => 200, 'source_sha' => $sha1, 'elements' => []];

        $browser = $this->mock(BrowserWorker::class);
        $browser->shouldReceive('start')->once()->andReturn(['session_id' => 's1', 'snapshot' => $homeSnap1]);
        $browser->shouldReceive('act')->once()->with('s1', ['tool' => 'assert_page'])->andReturn(['snapshot' => $homeSnap1, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser->shouldReceive('act')->once()->with('s1', ['tool' => 'navigate', 'url' => $alreadyOk])->andReturn(['snapshot' => $okSnap]);
        $browser->shouldReceive('act')->once()->with('s1', ['tool' => 'assert_page'])->andReturn(['snapshot' => $okSnap, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser->shouldReceive('close')->once()->with('s1')->andReturn(['artifacts' => []]);
        $this->mock(ModelClient::class);
        $this->mock(GitHubAppClient::class);
        $this->mock(RepairSandbox::class);

        app(QaAgent::class)->run($run1->id);

        $this->assertTrue($project->qaMemories()->where('url', $alreadyOk)->where('outcome', 'passed')->exists());

        // Same commit ($sha1): Run 2 has 1 link hop and skips $alreadyOk to test $untested.
        $run2 = QaRun::factory()->for($project)->create(['automatic' => true, 'base_sha' => $sha1]);
        $homeSnap2 = ['url' => $home, 'document_status' => 200, 'source_sha' => $sha1, 'elements' => [
            ['tag' => 'a', 'text' => 'Already OK', 'read_only_url' => $alreadyOk],
            ['tag' => 'a', 'text' => 'Untested', 'read_only_url' => $untested],
        ]];
        $untestedSnap = ['url' => $untested, 'document_status' => 200, 'source_sha' => $sha1, 'elements' => []];

        $browser2 = $this->mock(BrowserWorker::class);
        $browser2->shouldReceive('start')->once()->andReturn(['session_id' => 's2', 'snapshot' => $homeSnap2]);
        $browser2->shouldReceive('act')->once()->with('s2', ['tool' => 'assert_page'])->andReturn(['snapshot' => $homeSnap2, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser2->shouldReceive('act')->once()->with('s2', ['tool' => 'navigate', 'url' => $untested])->andReturn(['snapshot' => $untestedSnap]);
        $browser2->shouldReceive('act')->once()->with('s2', ['tool' => 'assert_page'])->andReturn(['snapshot' => $untestedSnap, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser2->shouldReceive('close')->once()->with('s2')->andReturn(['artifacts' => []]);

        app(QaAgent::class)->run($run2->id);
        $this->assertSame([$home, $untested], $run2->fresh()->report['checked_pages']);

        // Record a prior defect on $priorIssue on $sha1, then move to new commit $sha2.
        ProjectQaMemoryEntry::query()->create([
            'project_id' => $project->id,
            'commit_sha' => $sha1,
            'kind' => 'defect',
            'scope_key' => 'defect:prior-issue',
            'title' => 'Prior server error',
            'url' => $priorIssue,
            'sector' => 'backend',
            'outcome' => 'diagnosed',
        ]);
        $project->update(['deployed_sha' => $sha2]);

        $run3 = QaRun::factory()->for($project)->create(['automatic' => true, 'base_sha' => $sha2]);
        $homeSnap3 = ['url' => $home, 'document_status' => 200, 'source_sha' => $sha2, 'elements' => [
            ['tag' => 'a', 'text' => 'Other brand new page', 'read_only_url' => $home.'/brand-new'],
            ['tag' => 'a', 'text' => 'Prior Issue', 'read_only_url' => $priorIssue],
        ]];
        $recheckSnap = ['url' => $priorIssue, 'document_status' => 200, 'source_sha' => $sha2, 'elements' => []];

        $browser3 = $this->mock(BrowserWorker::class);
        $browser3->shouldReceive('start')->once()->andReturn(['session_id' => 's3', 'snapshot' => $homeSnap3]);
        $browser3->shouldReceive('act')->once()->with('s3', ['tool' => 'assert_page'])->andReturn(['snapshot' => $homeSnap3, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser3->shouldReceive('act')->once()->with('s3', ['tool' => 'navigate', 'url' => $priorIssue])->andReturn(['snapshot' => $recheckSnap]);
        $browser3->shouldReceive('act')->once()->with('s3', ['tool' => 'assert_page'])->andReturn(['snapshot' => $recheckSnap, 'assertion' => ['type' => 'page', 'passed' => true]]);
        $browser3->shouldReceive('close')->once()->with('s3')->andReturn(['artifacts' => []]);

        app(QaAgent::class)->run($run3->id);
        $this->assertSame([$home, $priorIssue], $run3->fresh()->report['checked_pages']);
    }

    public function test_native_repair_avoids_duplicate_repair_for_already_fixed_findings_unless_guidance_requests_refix(): void
    {
        $sha = str_repeat('a', 40);
        $project = Project::factory()->local()->publishing()->create([
            'website_url' => 'http://127.0.0.1:9000',
            'repository_url' => 'https://github.com/fixture/repair',
            'deployed_sha' => $sha,
        ]);

        $priorRun = QaRun::factory()->for($project)->create([
            'base_sha' => $sha,
            'status' => 'ready_for_review',
            'finished_at' => now(),
            'pr_url' => 'https://github.com/fixture/repair/pull/10',
        ]);
        $priorFinding = $priorRun->findings()->create([
            'title' => 'Controller throws 500 on summary',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Returns HTTP 200',
            'actual' => 'Returned HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'http://127.0.0.1:9000/summary'],
        ]);
        $priorRun->update(['report' => ['verified_findings' => [$priorFinding->id]]]);
        app(ProjectQaMemory::class)->recordRun($priorRun->fresh());

        $tree = [['path' => 'app/Http/Controllers/SummaryController.php', 'size' => 120]];
        $this->mock(GitHubAppClient::class);

        // Case 1: Only already-fixed finding on same commit -> skips model repair entirely.
        $runAllFixed = QaRun::factory()->for($project)->create(['base_sha' => $sha]);
        $runAllFixed->findings()->create([
            'title' => 'Controller throws 500 on summary',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Returns HTTP 200',
            'actual' => 'Returned HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'http://127.0.0.1:9000/summary'],
        ]);

        $modelNoCalls = $this->mock(ModelClient::class);
        $modelNoCalls->shouldNotReceive('toolTurn');
        $result1 = app(NativeRepair::class)->propose($runAllFixed, $modelNoCalls, $tree, [], fn () => null, fn () => ['status' => 'pending']);
        $this->assertSame([], $result1['files']);
        $this->assertSame('no_edit_staged', $result1['reason']);

        // Case 2: One already-fixed finding + one new finding -> only new finding sent in findings, project_memory passed.
        $runMixed = QaRun::factory()->for($project)->create(['base_sha' => $sha]);
        $runMixed->findings()->create([
            'title' => 'Controller throws 500 on summary',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Returns HTTP 200',
            'actual' => 'Returned HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'http://127.0.0.1:9000/summary'],
        ]);
        $newFinding = $runMixed->findings()->create([
            'title' => 'New missing validation on profile',
            'severity' => 'medium',
            'status' => 'observed',
            'expected' => 'Validates email',
            'actual' => 'Accepts blank email',
            'evidence' => ['sector' => 'backend', 'rule' => 'model_observed_defect', 'url' => 'http://127.0.0.1:9000/profile'],
        ]);

        $modelMixed = $this->mock(ModelClient::class);
        $modelMixed->shouldReceive('toolTurn')->once()->andReturnUsing(function (string $system, string $initial) use ($newFinding): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$newFinding->id], array_column($decoded['findings'], 'id'));
            $this->assertCount(1, $decoded['project_memory']['already_fixed_this_commit']);

            return ['assistant' => 'done', 'calls' => [['id' => 'c1', 'name' => 'finish_repair', 'arguments' => ['diagnosis' => 'Checked.', 'finding_ids' => []]]]];
        });
        app(NativeRepair::class)->propose($runMixed, $modelMixed, $tree, [], fn () => null, fn () => ['status' => 'pending']);

        // Case 3: Guidance explicitly requests re-fixing -> already-fixed finding IS included.
        $runRefix = QaRun::factory()->for($project)->create([
            'base_sha' => $sha,
            'guidance' => 'Please re-fix the summary controller issue.',
        ]);
        $refixFinding = $runRefix->findings()->create([
            'title' => 'Controller throws 500 on summary',
            'severity' => 'high',
            'status' => 'observed',
            'expected' => 'Returns HTTP 200',
            'actual' => 'Returned HTTP 500',
            'evidence' => ['sector' => 'backend', 'rule' => 'backend.page-http-response', 'url' => 'http://127.0.0.1:9000/summary'],
        ]);

        $modelRefix = $this->mock(ModelClient::class);
        $modelRefix->shouldReceive('toolTurn')->once()->andReturnUsing(function (string $system, string $initial) use ($refixFinding): array {
            $decoded = json_decode($initial, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$refixFinding->id], array_column($decoded['findings'], 'id'));

            return ['assistant' => 'done', 'calls' => [['id' => 'c1', 'name' => 'finish_repair', 'arguments' => ['diagnosis' => 'Rechecked.', 'finding_ids' => []]]]];
        });
        app(NativeRepair::class)->propose($runRefix, $modelRefix, $tree, [], fn () => null, fn () => ['status' => 'pending']);
    }
}
