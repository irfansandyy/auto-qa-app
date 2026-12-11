<?php

namespace App\Services;

use App\Jobs\ExecuteQaRun;
use App\Models\Project;
use App\Models\QaRun;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\RepositoryUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class QaAgent
{
    private const MAX_AUTOMATIC_LINKS = 10;

    private const AUTOMATIC_COVERAGE = 'Checked the starting page and sampled visible links on the same site. Forms and signed-in behavior were not tested.';

    private const ADVANCED_COVERAGE = 'Coverage applies to the enabled sectors and the samples listed in this report.';

    private ?string $qaPassword = null;

    private ?ModelClient $runModel = null;

    public function __construct(
        private BrowserWorker $browser,
        private ModelClient $model,
        private GitHubAppClient $github,
        private TargetPolicy $targets,
        private PatchPolicy $patches,
        private RepairSandbox $sandbox,
    ) {}

    public function run(int $id): void
    {
        $run = QaRun::with('project.user')->findOrFail($id);
        $locale = app()->getLocale();
        if (in_array($run->project->user->locale, ['en', 'id'], true)) {
            app()->setLocale($run->project->user->locale);
        }
        try {
            Context::scope(fn () => $this->execute($run), RunDiagnostics::context($run), ['qa_run_id' => $id, 'qa_model_attempts' => []]);
        } finally {
            app()->setLocale($locale);
        }
    }

    private function execute(QaRun $run): void
    {
        $this->runModel = null;
        if ($run->status === 'publication_queued') {
            $this->publishReviewedRepair($run);

            return;
        }
        if ($run->status === 'publishing') {
            $this->finish($run, $run->pr_url ? 'ready_for_review' : 'ready_to_publish', [...$run->report,
                'publication_notice' => __('qa-workflow.publish_interrupted')]);

            return;
        }
        if ($run->status !== 'queued') {
            return;
        }
        app(RunActivityFeed::class)->reset();
        Context::addHidden('qa_run_deadline', microtime(true) + max(120, ExecuteQaRun::TIMEOUT - 180));
        $session = null;
        try {
            $identity = $run->automatic ? [] : $this->makeQaIdentity($run);
            $project = $run->project;
            $needsBrowser = ! $run->advanced || QaSectors::needsBrowser($run->qaSectors());
            if ($needsBrowser) {
                $this->targets->assertAllowed($project->website_url, $project->target_mode);
            }
            $this->updateActive($run, ['status' => 'testing', 'started_at' => now(), 'error' => null]);
            $this->recordProgress($run, 'scanning_website', 'Opening the website and starting browser checks.', 15, ['pages_audited' => 0]);
            if (! $run->automatic) {
                $this->userModel($project);
            }
            if ($needsBrowser) {
                $this->step($run, 'start', 'Starting an isolated browser session.', $run->automatic ? ['message' => 'starting'] : []);
            }
            if ($run->advanced) {
                $this->runAdvancedReview($run);

                return;
            }
            $state = $run->automatic
                ? $this->browser->start($project->website_url, $project->target_mode, true)
                : $this->browser->start($project->website_url, $project->target_mode);
            $session = $state['session_id'];
            $this->assertActive($run);
            if ($run->automatic || $this->previewArtifact($state) !== null) {
                $this->step($run, 'observe', 'Opened the starting page.', ['message' => 'opened', ...$this->browserStepData($state)]);
            }
            if ($run->automatic) {
                $journey = $this->checkAutomaticJourney($run, $session, $state);
                $closed = $this->browser->close($session);
                $session = null;
                $this->completeAutomaticJourney($run, $journey, $closed['artifacts'] ?? []);

                return;
            }
            $snapshot = $state['snapshot'];
            $formSnapshot = $snapshot;
            $sourceSha = $snapshot['source_sha'] ?? null;
            $actions = [];
            $failure = $this->observeFailure($run, $session, $state);
            $passedAssertions = 0;
            $budget = min(40, max(1, config('autoqa.max_steps', 25)));
            $staleCorrectionUsed = false;
            $instruction = 'You are a web QA agent. Return exactly one JSON object with a required tool key. Allowed schemas: {"tool":"click","id":"current-element-id"}, {"tool":"fill","id":"current-element-id","value":string}, {"tool":"select","id":"current-element-id","value":"option-value"}, {"tool":"press","key":"Enter"}, {"tool":"navigate","url":"full same-origin URL"}, {"tool":"assert_text","text":"expected visible text"}, {"tool":"assert_url","url":"full expected URL"}, {"tool":"finish","outcome":"passed|blocked","summary":"observed coverage"}. Element IDs refresh after every browser action. Use IDs only from the current page snapshot; previous actions identify controls by label and text, never reusable IDs. The qa_identity object contains synthetic disposable test data, never operator credentials. Use its name for name fields, email for email fields, and the same password for password and confirmation fields; use field-appropriate data for other requested inputs. Never enter schema placeholder text as a field value. Leave optional inputs empty unless the goal explicitly requests a value. Leave deliberately blank or omitted controls empty and preserve requested invalid-input cases. Test the user goal and expected behavior. Use the required and has_value booleans in the current snapshot to identify fields that still need input. For a valid-input journey, complete applicable required controls before submitting; filling a confirmation control does not fill its matching control. After submitting, inspect the observed page text and field state for validation feedback before asserting success. Resolve unintended validation feedback within the remaining step budget, and assert successful behavior only once it is observed. Finish passed only after a successful browser assertion checks the expected behavior. Never delete records, send messages, buy, pay, or leave the target origin. A HTTP 422 during invalid-input testing can be expected. Stop when the requested behavior is checked or cannot be checked. Do not claim any behavior you did not observe.';
            for ($i = 0; $i < $budget; $i++) {
                if ($failure) {
                    break;
                }
                $this->assertActive($run);
                $decision = $this->userModel($project)->decide(
                    $instruction,
                    ['goal' => $run->goal, 'expected_behavior' => $run->expected_behavior, 'qa_identity' => $identity,
                        'page' => $snapshot, 'previous_actions' => $this->modelHistory(array_slice($actions, -8)), 'steps_remaining' => $budget - $i],
                    null,
                    QaDecisionSchemas::browserAction(),
                );
                $this->assertActive($run);
                if (! $staleCorrectionUsed && $this->isStaleElementDecision($decision, $snapshot)) {
                    if ($i + 1 >= $budget) {
                        throw new RuntimeException('The action limit was reached before the expired element reference could be corrected.');
                    }
                    $staleCorrectionUsed = true;
                    $i++;
                    $this->assertActive($run);
                    $decision = $this->userModel($project)->decide($instruction.' Correct the rejected reference using the current page snapshot. No browser action was executed for the rejected decision.',
                        ['goal' => $run->goal, 'expected_behavior' => $run->expected_behavior, 'qa_identity' => $identity,
                            'page' => $snapshot, 'previous_actions' => $this->modelHistory(array_slice($actions, -8)),
                            'validation_error' => 'The previous decision referenced an element outside the current page snapshot. Choose an ID from the current snapshot only.',
                            'steps_remaining' => $budget - $i], null, QaDecisionSchemas::browserAction());
                    $this->assertActive($run);
                }
                $action = $this->validateAction($decision, $snapshot);
                if ($action['tool'] === 'finish') {
                    $completed = $action['outcome'] === 'passed' && $passedAssertions > 0;
                    $this->finish($run, $completed ? 'completed' : 'blocked',
                        ['summary' => $completed || $action['outcome'] === 'blocked' ? $action['summary'] : 'The agent did not produce a passing browser assertion. The requested behavior is unverified.', 'actions' => $this->redactActions($actions), 'passed_assertions' => $passedAssertions, 'coverage' => 'Only recorded actions and assertions were evaluated.']);
                    break;
                }
                $before = $snapshot;
                if (collect($before['elements'] ?? [])->contains(fn ($element) => in_array($element['tag'] ?? '', ['input', 'select', 'textarea'], true))) {
                    $formSnapshot = $before;
                }
                $result = $this->browser->act($session, $action);
                $this->assertActive($run);
                $snapshot = $result['snapshot'];
                $observedSha = $snapshot['source_sha'] ?? null;
                if ($sourceSha && $observedSha && $sourceSha !== $observedSha) {
                    throw new RuntimeException('The target source commit changed during the journey. Start a new run on a stable deployment.');
                }
                $sourceSha ??= $observedSha;
                $replay = $action;
                if (isset($action['id'])) {
                    $replay['target'] = collect($before['elements'] ?? [])->firstWhere('id', $action['id']);
                }
                $actions[] = $replay;
                $this->step($run, 'action', $this->actionSummary($action, $replay['target'] ?? null),
                    ['action' => $this->redactActions([$replay])[0], ...$this->browserStepData($result)]);
                if (($result['assertion']['passed'] ?? null) === true) {
                    $passedAssertions++;
                }
                $failure = $this->observeFailure($run, $session, $result);
            }
            $closed = $this->browser->close($session);
            $artifacts = $closed['artifacts'] ?? [];
            $session = null;
            $this->assertActive($run);
            if (! $failure) {
                if ($run->fresh()->status === 'testing') {
                    $this->finish($run, 'blocked', ['summary' => 'The action limit was reached. The remaining goal was not tested.', 'actions' => $this->redactActions($actions)]);
                }
                $run->refresh();
                $this->updateActive($run, ['report' => array_merge($run->report ?? [], ['artifacts' => $artifacts])]);

                return;
            }
            $this->updateActive($run, ['report' => ['failure' => $failure, 'actions' => $this->redactActions($actions), 'artifacts' => $artifacts]]);
            if (blank($project->repository_url) || $run->run_mode === QaRun::CHECKS_ONLY) {
                $summary = $failure['network_errors']
                    ? 'The website returned HTTP '.$failure['network_errors'][0]['status'].' during the recorded journey.'
                    : 'Expected behavior was not observed in a recorded browser assertion.';
                $this->finish($run, 'report_ready', array_merge($run->report, [
                    'summary' => $summary.' The report includes the finding, recorded actions and browser evidence.',
                    'coverage' => 'Only recorded actions and assertions were evaluated.',
                ]));

                return;
            }
            $snapshot['source_sha'] = $sourceSha;
            $this->repair($run, $actions, $snapshot, $formSnapshot, $identity);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($run, $e) {
                $current = QaRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== 'cancelled') {
                    $modern = isset($current->report['setup']);
                    $message = $modern ? __('qa-workflow.run_interrupted') : $this->redactIdentityData($e->getMessage());
                    RunDiagnostics::event($current, $current->status, 'exception', [
                        'exception_type' => $e::class, 'candidate_retained' => ! empty($current->patch_files),
                        'frames' => RunDiagnostics::frames($e),
                    ]);
                    $report = $this->includeModelAttempts($current->report ?? []);
                    $persistedFeed = $report['progress']['feed'] ?? null;
                    $memoryFeed = app(RunActivityFeed::class)->entries();
                    $latestFeed = is_array($persistedFeed) && count($persistedFeed) >= count($memoryFeed)
                        ? $persistedFeed
                        : $memoryFeed;
                    if (is_array($latestFeed) && $latestFeed !== []) {
                        $report['agent_feed'] = RunActivityFeed::finalizeEntries($latestFeed, 'error');
                    }
                    if ($modern) {
                        $report['rule_results'] = app(RuleExecution::class)->finalize($current, false);
                    }
                    $current->update(['status' => 'failed', 'error' => $message, 'report' => $report, 'finished_at' => now()]);
                    $this->step($run, 'error', $message);
                }
            });
        } finally {
            if ($session) {
                try {
                    $this->browser->close($session);
                } catch (\Throwable) {
                }
            }
            if ($run->getRawOriginal('target_credentials') !== null) {
                QaRun::whereKey($run->id)->update(['target_credentials' => null]);
            }
            $this->qaPassword = null;
        }
    }

    private function runAdvancedReview(QaRun $run): void
    {
        $sectors = $run->qaSectors();
        $needsBrowser = QaSectors::needsBrowser($sectors);
        $usesNativeBrowser = $needsBrowser && $run->review_depth !== null
            && (! isset($run->report['setup']) || filled($run->guidance) || $run->getRawOriginal('target_credentials') !== null);
        [$journey, $artifacts] = $needsBrowser && ! $usesNativeBrowser ? $this->runBrowserReview($run) : [null, []];
        $sourceSha = $journey['snapshot']['source_sha'] ?? null;
        $guided = null;
        $planningReference = null;
        $guidedAudit = [
            'frontend' => ['status' => 'not_checked', 'pages_reviewed' => 0],
            'hardening' => ['status' => 'not_checked'],
            'performance' => ['status' => 'not_checked', 'pages_reviewed' => 0, 'metrics' => []],
        ];
        $guidedFrontendAttempts = 0;
        $guidedPerformanceAttempts = 0;
        $guidedPerformancePartial = false;
        $guidedPagesObserved = 0;
        $guidedVisitedUrls = [];

        if ($usesNativeBrowser) {
            $observeRules = function (string $session, array $snapshot, bool $isFirstPage = false) use (
                $run,
                $sectors,
                &$guidedAudit,
                &$guidedFrontendAttempts,
                &$guidedPerformanceAttempts,
                &$guidedPerformancePartial,
                &$guidedPagesObserved,
                &$guidedVisitedUrls
            ): array {
                app(RuleExecution::class)->document($run, $snapshot);
                $pageSectors = $isFirstPage
                    ? array_values(array_intersect($sectors, ['security', 'ui', 'ux', 'performance']))
                    : array_values(array_intersect($sectors, ['ui', 'ux', 'performance']));
                $url = $snapshot['url'] ?? null;
                if (is_string($url)) {
                    $guidedVisitedUrls[] = $url;
                }
                if ($pageSectors !== [] && is_string($url)
                    && is_int($snapshot['document_status'] ?? null) && $snapshot['document_status'] >= 200 && $snapshot['document_status'] < 300) {
                    $guidedFrontendAttempts += array_intersect($pageSectors, ['ui', 'ux']) !== [] ? 1 : 0;
                    $guidedPerformanceAttempts += in_array('performance', $pageSectors, true) ? 1 : 0;
                    $guidedPagesObserved++;
                    $review = $this->inspectPage($run, $session, $url, $pageSectors);
                    if ($review['frontend']['status'] === 'reviewed') {
                        $guidedAudit['frontend'] = [
                            ...$review['frontend'],
                            'pages_reviewed' => $guidedAudit['frontend']['pages_reviewed'] + 1,
                        ];
                    }
                    if ($isFirstPage && $review['hardening']['status'] !== 'not_checked') {
                        $guidedAudit['hardening'] = $review['hardening'];
                    }
                    if (in_array($review['performance']['status'], ['reviewed', 'partial'], true)) {
                        $guidedAudit['performance']['pages_reviewed']++;
                        $guidedPerformancePartial = $guidedPerformancePartial || $review['performance']['status'] === 'partial';
                        foreach ($review['performance']['metrics'] as $metric => $value) {
                            $guidedAudit['performance']['metrics'][$metric] = max($value, $guidedAudit['performance']['metrics'][$metric] ?? 0);
                        }
                    }
                    $this->recordProgress(
                        $run,
                        'scanning_website',
                        'Scanned website page and audited accessibility, layout, and security signals.',
                        min(45, 18 + ($guidedPagesObserved * 6)),
                        ['pages_audited' => $guidedPagesObserved],
                    );

                    return $review['snapshot'] ?? $snapshot;
                }

                return $snapshot;
            };

            $observeLink = function (string $session, array $snapshot) use ($run, $sectors, &$guidedVisitedUrls): void {
                if (! in_array('ux', $sectors, true)) {
                    return;
                }
                $linkRule = $run->fresh()?->report['rule_results']['ux.visible-link-destination'] ?? null;
                if (($linkRule['status'] ?? null) !== 'pending') {
                    return;
                }
                $visited = array_values(array_unique(array_filter([...$guidedVisitedUrls, $snapshot['url'] ?? null], 'is_string')));
                $link = $this->nextAutomaticLink($snapshot, $this->targets->origin($run->project->website_url), $visited, GuidedRunInput::guidance($run->guidance), []);
                if ($link === null || ! isset($link['target']['id'])) {
                    return;
                }
                $linkState = $this->browser->act($session, ['tool' => 'follow_link', 'url' => $link['url'], 'id' => $link['target']['id']]);
                if (($linkState['assertion']['type'] ?? null) === 'link') {
                    $success = ($linkState['assertion']['passed'] ?? false) === true;
                    app(RuleExecution::class)->link($run, $linkState['snapshot'], $link['url'], $success);
                    if (! $success && (($linkState['assertion']['navigated'] ?? false) === false || ($linkState['snapshot']['document_status'] ?? 500) < 400)) {
                        $run->findings()->create([
                            'title' => 'A visible link did not open its page',
                            'severity' => 'medium',
                            'status' => 'observed',
                            'expected' => 'Activating the link opens an ordinary page with visible content.',
                            'actual' => 'The browser did not observe the expected page after activating the link.',
                            'evidence' => [
                                'sector' => 'ux',
                                'rule' => 'ux.visible-link-destination',
                                'category' => 'frontend',
                                'url' => $link['url'],
                                'artifact' => $this->previewArtifact($linkState),
                            ],
                        ]);
                    }
                }
            };

            $extended = $run->review_depth === 'extended';
            $configuredBrowser = $extended
                ? max(60, (int) config('autoqa.browser_review_extended_timeout', 1200))
                : max(60, (int) config('autoqa.browser_review_timeout', 600));
            $runDeadline = Context::getHidden('qa_run_deadline');
            $browserDeadline = microtime(true) + $configuredBrowser;
            if (is_float($runDeadline)) {
                $remainingRun = max(60.0, $runDeadline - microtime(true));
                $hasRepoRepair = $run->run_mode === QaRun::CHECK_AND_FIX && filled($run->project->repository_url);
                $phaseCap = $hasRepoRepair ? max(60.0, $remainingRun * 0.40) : max(60.0, $remainingRun - 120.0);
                $browserDeadline = microtime(true) + min((float) $configuredBrowser, $phaseCap);
            }

            $guided = app(GuidedBrowserReview::class)->review(
                $run,
                fn () => $this->assertActive($run),
                fn (string $summary, array $state = []) => $this->step($run, 'action', $summary, $state === [] ? [] : [
                    ...($this->previewArtifact($state) ? ['preview_artifact' => $this->previewArtifact($state)] : []),
                    'guided' => true,
                ]),
                function (?string $guidedSha) use ($run, $sourceSha, &$planningReference): array {
                    if ($sourceSha && $guidedSha && $sourceSha !== $guidedSha) {
                        return [];
                    }

                    return $planningReference = $this->resolveSourceReference($run, $guidedSha ?? $sourceSha) ?? [];
                },
                $observeRules,
                $this->userModel($run->project),
                $observeLink,
                $browserDeadline,
            );
            $this->updateActive($run, ['target_credentials' => null]);
            if ($guidedFrontendAttempts > 0 && $guidedAudit['frontend']['pages_reviewed'] !== $guidedFrontendAttempts) {
                $guidedAudit['frontend']['status'] = $guidedAudit['frontend']['pages_reviewed'] === 0 ? 'unavailable' : 'partial';
            }
            if ($guidedPerformanceAttempts > 0) {
                $guidedAudit['performance']['status'] = match (true) {
                    $guidedAudit['performance']['pages_reviewed'] === 0 => 'unavailable',
                    $guidedPerformancePartial || $guidedAudit['performance']['pages_reviewed'] < $guidedPerformanceAttempts => 'partial',
                    default => 'reviewed',
                };
            }
            if (($guided['source_conflict'] ?? false) || (! empty($guided['source_sha']) && $sourceSha && $sourceSha !== $guided['source_sha'])) {
                $sourceSha = 'changed-during-review';
            } else {
                $sourceSha ??= $guided['source_sha'];
            }
            $enricher = app(FindingEvidenceEnricher::class);
            $effectiveSha = is_string($planningReference['sha'] ?? null) ? $planningReference['sha'] : $sourceSha;
            foreach (array_filter($guided['scenarios'], fn (array $scenario): bool => $scenario['status'] === 'failed') as $scenario) {
                $screenshot = $scenario['artifact'] ?? $scenario['preview_artifact'] ?? null;
                $evidence = [
                    ...array_intersect_key($scenario, array_flip(['sector', 'category', 'url', 'reproduction_steps', 'root_cause_analysis', 'suggested_code_fix', 'preview_artifact'])),
                    ...($screenshot !== null ? ['artifact' => $screenshot, 'preview_artifact' => $screenshot] : []),
                    'rule' => 'model_observed_defect',
                ];
                $textForPath = ($scenario['root_cause_analysis'] ?? '').' '.($scenario['suggested_code_fix'] ?? '');
                if (preg_match('~\b((?:app|resources|routes|config|public|src)/[A-Za-z0-9_./-]+\.(?:php|blade\.php|css|js|ts|tsx|jsx))\b~', $textForPath, $pathMatch) === 1
                    && GuidedProjectSource::supports($pathMatch[1])) {
                    $evidence['path'] = $pathMatch[1];
                    $sourceUrl = $enricher->githubPermalink($run->project->repository_url, $effectiveSha, $pathMatch[1]);
                    if ($sourceUrl !== null) {
                        $evidence['source_url'] = $sourceUrl;
                    }
                }
                $evidence['references'] = $enricher->referencesFor($evidence);
                $run->findings()->create(['title' => $scenario['title'], 'severity' => $scenario['severity'] ?? 'medium', 'status' => 'observed',
                    'expected' => $scenario['expected'], 'actual' => $scenario['observed'], 'evidence' => $evidence]);
            }
        }
        $reference = $planningReference && (! $sourceSha || ($planningReference['sha'] ?? null) === $sourceSha)
            ? $planningReference : $this->resolveSourceReference($run, $sourceSha);
        $repository = $this->reviewRepository($run, $reference, $sectors);
        $sourceReport = $reference === null ? [] : ['source_reference' => $reference];
        if ($guided !== null) {
            $sourceReport += ['guided_scenarios' => $guided['scenarios'], 'guided_budget' => $guided['budget'],
                'guided_trace' => $guided['diagnostics'] ?? []];
            $artifacts = [...$artifacts, ...($guided['artifacts'] ?? [])];
        }
        if (isset($reference['sha'])) {
            $this->updateActive($run, ['base_sha' => $reference['sha']]);
        }
        $audit = [
            'frontend' => $journey['frontend'] ?? $guidedAudit['frontend'],
            'hardening' => $journey['hardening'] ?? $guidedAudit['hardening'],
            'performance' => $journey['performance'] ?? $guidedAudit['performance'],
            'browser_status' => match (true) {
                ! $needsBrowser => 'disabled',
                ($guided['observed'] ?? false) || $guidedPagesObserved > 0 => 'reviewed',
                $journey === null => 'unavailable',
                $journey['checked_pages'] === [] && $journey['failure'] === null => 'unavailable',
                default => 'reviewed',
            },
            'repository' => $repository,
        ];
        $audit['sectors'] = QaSectors::coverage($sectors, $audit, $run->findings()->get(['evidence']));

        if ($guided !== null) {
            $this->completeGuidedReview($run, $guided, $journey, $artifacts, $audit, $sourceReport);

            return;
        }

        if ($journey === null) {
            $completed = ! $needsBrowser && $this->completeSectorCoverage($audit) && ! $run->findings()->exists();
            $guidanceOnly = array_intersect($sectors, QaSectors::ALL) === [];
            $this->finish($run, $completed ? 'completed' : 'report_ready', [
                ...$sourceReport,
                'message' => match (true) {
                    $guidanceOnly => 'rule_reference_only',
                    $needsBrowser => 'browser_review_unavailable',
                    default => 'advanced_complete',
                },
                'summary' => match (true) {
                    $guidanceOnly => 'Rule references are ready for manual review.',
                    $needsBrowser => 'The browser review could not finish. See the reported coverage.',
                    default => 'The requested source review has finished. See the coverage for each enabled sector.',
                },
                'audit' => $audit, 'artifacts' => $artifacts, 'coverage' => self::ADVANCED_COVERAGE,
            ]);

            return;
        }

        $this->completeAutomaticJourney($run, $journey, $artifacts, $audit, $sourceReport);
    }

    private function completeGuidedReview(QaRun $run, array $guided, ?array $journey, array $artifacts, array $audit, array $sourceReport): void
    {
        $failed = array_values(array_filter($guided['scenarios'], fn (array $result): bool => $result['status'] === 'failed'));
        $passed = count(array_filter($guided['scenarios'], fn (array $result): bool => $result['status'] === 'passed'));
        $incomplete = count($guided['scenarios']) - $passed - count($failed);
        if ($failed === [] && $run->run_mode === QaRun::CHECK_AND_FIX && filled($run->project->repository_url)) {
            $failed = array_slice($this->repairableFindings($run), 0, 6);
        }
        $summary = $guided['summary'] ?? sprintf('Browser review recorded %d passing, %d failing and %d unverified results.', $passed, count($failed), $incomplete);
        $report = [...$sourceReport, 'summary' => $summary, 'audit' => $audit, 'artifacts' => $artifacts,
            'actions' => $journey['actions'] ?? [], 'checked_pages' => $guided['checked_pages'] ?? $journey['checked_pages'] ?? [], 'coverage' => self::ADVANCED_COVERAGE];
        if ($run->run_mode !== QaRun::CHECK_AND_FIX || blank($run->project->repository_url) || $failed === []) {
            $outcome = $run->run_mode === QaRun::CHECK_AND_FIX ? [
                'repair_outcome' => ['code' => 'no_reproduced_behavior', 'detail' => 'No browser defect was recorded for repair. Review coverage and any blockers.'],
            ] : [];
            $hasFindings = $failed !== [] || $incomplete > 0 || $run->findings()->exists() || ! $this->completeSectorCoverage($audit);
            $this->finish($run, $hasFindings ? 'report_ready' : 'completed', [...$report, ...$outcome]);

            return;
        }

        $priority = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        $failure = collect($failed)->sortBy(fn (array $finding): int => $priority[$finding['severity'] ?? 'medium'])->first();
        $this->updateActive($run, ['report' => [...$report, 'failure' => [
            ...$failure, 'kind' => 'guided_behavior', 'url' => $failure['url'] ?? ($guided['page_url'] ?? null),
            'related_failures' => array_slice(array_values(array_filter($failed, fn (array $result): bool => $result !== $failure)), 0, 5),
        ]]]);
        try {
            $this->repair($run, [], $journey['snapshot'] ?? [], [], []);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            $this->assertActive($run);
            if (isset($run->report['setup'])) {
                RunDiagnostics::event($run, $run->status, 'repair_interrupted', [
                    'exception_type' => $exception::class, 'candidate_retained' => ! empty($run->patch_files),
                ]);
                $this->finish($run, $run->patch_files ? 'suggestion_ready' : 'report_ready', [...$run->report,
                    'repair_outcome' => ['code' => 'repair_interrupted', 'detail' => __('qa-workflow.repair_interrupted')]]);

                return;
            }
            $detail = match (true) {
                $exception instanceof InvalidArgumentException => 'The proposed changes failed repair validation. No code was published.',
                str_starts_with($exception->getMessage(), 'GitHub API request failed') => $exception->getMessage(),
                str_starts_with($exception->getMessage(), 'The model returned invalid structured output') => 'The model returned invalid repair JSON.',
                str_starts_with($exception->getMessage(), 'The model response was incomplete') => 'The model response ended before it returned a complete repair.',
                default => 'The repair could not obtain a usable source change. See the reproduced failure and run diagnostics.',
            };
            $trace = [...($run->report['guided_trace'] ?? []), ['event' => 'model_repair_failed', 'detail' => $detail]];
            $this->updateActive($run, ['report' => [...$run->report, 'guided_trace' => $trace]]);
            $this->finish($run, $run->patch_files ? 'suggestion_ready' : 'report_ready', [...$run->report,
                'repair_outcome' => ['code' => 'proposal_unavailable', 'detail' => $detail]]);
        }
    }

    /** @return array{?array, array} */
    private function runBrowserReview(QaRun $run): array
    {
        $project = $run->project;
        $journey = null;
        $session = null;
        $artifacts = [];
        try {
            $state = $this->browser->start($project->website_url, $project->target_mode, true);
            $session = $state['session_id'];
            $this->assertActive($run);
            $this->step($run, 'observe', 'Opened the starting page.', ['message' => 'opened', ...$this->browserStepData($state)]);
            $journey = $this->checkAutomaticJourney($run, $session, $state);
        } catch (RuntimeException) {
            $this->assertActive($run);
            $this->step($run, 'error', 'The browser review could not finish.', ['message' => 'browser_review_unavailable']);
        } finally {
            if ($session !== null) {
                try {
                    $artifacts = $this->browser->close($session)['artifacts'] ?? [];
                } catch (RuntimeException) {
                    $this->assertActive($run);
                }
            }
        }

        return [$journey, $artifacts];
    }

    /** @return array{sha: ?string, branch: ?string, origin: string}|null */
    private function resolveSourceReference(QaRun $run, ?string $observedSha): ?array
    {
        $project = $run->project;
        if (blank($project->repository_url)) {
            return null;
        }

        $branch = $project->base_branch;
        $configured = $project->deployed_sha;
        if (($configured && ! preg_match('/\A[0-9a-f]{40}\z/i', $configured))
            || ($observedSha && ! preg_match('/\A[0-9a-f]{40}\z/i', $observedSha))
            || ($configured && $observedSha && strcasecmp($configured, $observedSha) !== 0)) {
            return ['sha' => null, 'branch' => $branch, 'origin' => 'conflict'];
        }
        if ($configured || $observedSha) {
            return ['sha' => strtolower($configured ?: $observedSha), 'branch' => $branch, 'origin' => $configured ? 'configured' : 'observed'];
        }

        try {
            app(RepositoryAccess::class)->assertAllowed($project->user, $project->repository_url);
            if (filled($branch)) {
                $sha = $this->github->branchHead($project->repository_url, $branch);
            } else {
                $repository = $this->github->inspectRepository($project->repository_url);
                $sha = $repository['head_sha'];
                $branch = $repository['default_branch'];
            }

            return ['sha' => $sha, 'branch' => $branch, 'origin' => 'github_latest'];
        } catch (AuthorizationException) {
            return ['sha' => null, 'branch' => $branch, 'origin' => 'unauthorized'];
        } catch (RuntimeException|InvalidArgumentException) {
            return ['sha' => null, 'branch' => $branch, 'origin' => 'unavailable'];
        }
    }

    private function reviewRepository(QaRun $run, ?array $reference, array $sectors): array
    {
        if (! QaSectors::needsRepository($sectors)) {
            return ['source_status' => 'disabled', 'configuration_status' => 'disabled', 'advisory_status' => 'disabled', 'database_status' => 'disabled', 'query_status' => 'disabled', 'readability_status' => 'disabled'];
        }
        if (blank($run->project->repository_url)) {
            $coverage = ['source_status' => 'not_connected', 'configuration_status' => 'not_connected', 'advisory_status' => 'not_connected', 'database_status' => 'not_connected', 'query_status' => 'not_connected', 'readability_status' => 'not_connected'];
            app(RuleExecution::class)->repository($run, $coverage, []);

            return $coverage;
        }

        $this->assertActive($run);
        $this->recordProgress($run, 'auditing_source', 'Auditing repository source, configuration, and dependency advisories.', 54);
        $this->step($run, 'diagnosis', 'Reviewing approved source files and dependency advisories.', ['message' => 'repository_scan']);
        if (! isset($reference['sha'])) {
            $status = ($reference['origin'] ?? null) === 'unauthorized' ? 'unauthorized' : 'unavailable';

            return ['source_status' => $status, 'configuration_status' => $status, 'advisory_status' => $status, 'database_status' => $status, 'query_status' => $status, 'readability_status' => $status];
        }
        try {
            $review = app(RepositoryReview::class)->review($run->project, $reference['sha'], $run->guidance !== null ? GuidedRunInput::guidance($run->guidance) : null, $sectors);
        } catch (RuntimeException|AuthorizationException) {
            $this->assertActive($run);

            return ['source_status' => 'unavailable', 'configuration_status' => 'unavailable', 'advisory_status' => 'unavailable', 'database_status' => 'unavailable', 'query_status' => 'unavailable', 'readability_status' => 'unavailable'];
        }
        $this->assertActive($run);
        $run->findings()->createMany($review['findings']);
        app(RuleExecution::class)->repository($run, $review['coverage'], $review['findings']);
        if ($reference['origin'] === 'github_latest') {
            $review['coverage']['source_matches_deployment'] = false;
        }
        $filesReviewed = (int) ($review['coverage']['files_reviewed'] ?? 0)
            + (int) ($review['coverage']['migrations_reviewed'] ?? 0)
            + (int) ($review['coverage']['readability_files_reviewed'] ?? 0);
        app(RunActivityFeed::class)->recordStage('audit', 'Audited source code and dependencies', null, $filesReviewed.' files');
        $this->recordProgress($run, 'auditing_source', 'Completed source and dependency audit.', 64, ['files_audited' => $filesReviewed]);

        return $review['coverage'];
    }

    /**
     * @return array{actions: list<array<string, string>>, snapshot: array, failure: ?array, checked_pages: list<string>, passed: bool, control: list<array{tool: string, url: string}>, frontend: array, hardening: array, performance: array, memory_revisits: int}
     */
    private function checkAutomaticJourney(QaRun $run, string $session, array $state): array
    {
        $sourceSha = $state['snapshot']['source_sha'] ?? null;
        $origin = $this->targets->origin($run->project->website_url);
        $actions = [];
        $checkedPages = [];
        $visited = [$run->project->website_url];
        $linkLimit = min($run->review_depth === 'extended' ? 25 : self::MAX_AUTOMATIC_LINKS, intdiv(max(0, (int) config('autoqa.max_steps', 40) - 1), 2));
        $followedLinks = 0;
        $memoryRevisits = 0;
        $failure = null;
        $frontend = ['status' => 'not_checked', 'pages_reviewed' => 0];
        $hardening = ['status' => 'not_checked'];
        $performance = ['status' => 'not_checked', 'pages_reviewed' => 0, 'metrics' => []];
        $frontendAttempts = 0;
        $performanceAttempts = 0;
        $performancePartial = false;
        $scanSectors = $run->advanced ? array_values(array_intersect($run->qaSectors(), ['security', 'ui', 'ux', 'performance'])) : [];
        if ($run->advanced && array_intersect($run->qaSectors(), ['ui', 'ux', 'performance', 'backend']) === []) {
            $linkLimit = 0;
        }
        $knownRegressions = $linkLimit > 0 ? app(ProjectQaMemory::class)->regressionPages($run) : [];
        $commitPriority = $linkLimit > 0 ? $this->commitLinkPriority($run, $sourceSha) : [];

        while (true) {
            $snapshot = $state['snapshot'];
            $sourceSha = $this->automaticSource($sourceSha, $snapshot);
            $failure = $this->observeAutomaticFailure($run, $state, $followedLinks > 0);
            if ($failure !== null) {
                break;
            }
            $this->assertActive($run);
            $state = $this->browser->act($session, ['tool' => 'assert_page']);
            $this->assertActive($run);
            $snapshot = $state['snapshot'];
            $sourceSha = $this->automaticSource($sourceSha, $snapshot);
            $assertion = ['tool' => 'assert_page', 'url' => $snapshot['url']];
            $actions[] = $assertion;
            $this->step($run, 'action', 'Checked the page response and visible content.', [
                'message' => 'checked',
                'action' => $assertion,
                ...$this->browserStepData($state),
            ]);
            $failure = $this->observeAutomaticFailure($run, $state, $followedLinks > 0);
            $documentStatus = $snapshot['document_status'] ?? null;
            $pageSectors = $followedLinks === 0 ? $scanSectors : array_values(array_diff($scanSectors, ['security']));
            if ($pageSectors !== [] && is_int($documentStatus) && $documentStatus >= 200 && $documentStatus < 300) {
                $frontendAttempts += array_intersect($pageSectors, ['ui', 'ux']) !== [] ? 1 : 0;
                $performanceAttempts += in_array('performance', $pageSectors, true) ? 1 : 0;
                $review = $this->inspectPage($run, $session, $snapshot['url'], $pageSectors);
                if ($review['frontend']['status'] === 'reviewed') {
                    $frontend = [...$review['frontend'], 'pages_reviewed' => $frontend['pages_reviewed'] + 1];
                }
                if ($followedLinks === 0) {
                    $hardening = $review['hardening'];
                }
                if (in_array($review['performance']['status'], ['reviewed', 'partial'], true)) {
                    $performance['pages_reviewed']++;
                    $performancePartial = $performancePartial || $review['performance']['status'] === 'partial';
                    foreach ($review['performance']['metrics'] as $metric => $value) {
                        $performance['metrics'][$metric] = max($value, $performance['metrics'][$metric] ?? 0);
                    }
                }
                $snapshot = $review['snapshot'] ?? $snapshot;
            }
            if ($failure !== null || ($state['assertion']['passed'] ?? null) !== true) {
                break;
            }
            $checkedPages[] = $snapshot['url'];
            $visited[] = $snapshot['url'];
            $this->recordProgress(
                $run,
                'scanning_website',
                'Scanned '.count($checkedPages).' website page(s).',
                min(45, 18 + (count($checkedPages) * 6)),
                ['pages_audited' => count($checkedPages)],
            );
            if ($followedLinks >= $linkLimit) {
                break;
            }
            $link = $this->nextAutomaticLink($snapshot, $origin, $visited, GuidedRunInput::guidance($run->guidance), $knownRegressions, $commitPriority);
            if ($link === null) {
                break;
            }
            $followedLinks++;
            $visited[] = $link['url'];
            $navigation = ['tool' => 'navigate', 'url' => $link['url']];
            $this->assertActive($run);
            if (isset($run->report['rule_results']['ux.visible-link-destination'], $link['target']['id'])) {
                $navigation = ['tool' => 'follow_link', 'url' => $link['url'], 'target' => array_diff_key($link['target'], ['id' => true])];
                try {
                    $state = $this->browser->act($session, ['tool' => 'follow_link', 'url' => $link['url'], 'id' => $link['target']['id']]);
                } catch (RuntimeException) {
                    RunDiagnostics::event($run, 'visible_link', 'unavailable');
                    break;
                }
                if (($state['assertion']['type'] ?? null) === 'link') {
                    $success = ($state['assertion']['passed'] ?? false) === true;
                    app(RuleExecution::class)->link($run, $state['snapshot'], $link['url'], $success);
                    if (! $success && (($state['assertion']['navigated'] ?? false) === false || ($state['snapshot']['document_status'] ?? 500) < 400)) {
                        $run->findings()->create([
                            'title' => 'A visible link did not open its page', 'severity' => 'medium', 'status' => 'observed',
                            'expected' => 'Activating the link opens an ordinary page with visible content.',
                            'actual' => 'The browser did not observe the expected page after activating the link.',
                            'evidence' => ['sector' => 'ux', 'rule' => 'ux.visible-link-destination', 'category' => 'frontend',
                                'url' => $link['url'], 'artifact' => $this->previewArtifact($state)],
                        ]);
                        $actions[] = $navigation;
                        $snapshot = $state['snapshot'];
                        break;
                    }
                }
            } else {
                $state = $this->browser->act($session, $navigation);
            }
            $this->assertActive($run);
            if (isset($knownRegressions[$link['url']]) && ($state['snapshot']['url'] ?? null) === $link['url']) {
                $memoryRevisits++;
            }
            $actions[] = $navigation;
            $this->step($run, 'action', $link['label'] !== '' ? 'Opened link: '.$link['label'] : 'Opened a link from the page.', [
                'message' => $link['label'] !== '' ? 'link' : 'unlabelled_link',
                ...($link['label'] !== '' ? ['label' => $link['label']] : []),
                'action' => $navigation,
                ...$this->browserStepData($state),
            ]);
        }

        $snapshot['source_sha'] = $sourceSha;
        if ($frontendAttempts > 0 && $frontend['pages_reviewed'] !== $frontendAttempts) {
            $frontend['status'] = $frontend['pages_reviewed'] === 0 ? 'unavailable' : 'partial';
        }
        if ($performanceAttempts > 0) {
            $performance['status'] = match (true) {
                $performance['pages_reviewed'] === 0 => 'unavailable',
                $performancePartial || $performance['pages_reviewed'] < $performanceAttempts => 'partial',
                default => 'reviewed',
            };
        }
        $control = $failure !== null && isset($checkedPages[0]) && $checkedPages[0] !== $failure['url']
            ? [['tool' => 'assert_page', 'url' => $checkedPages[0]]]
            : [];

        return ['actions' => $actions, 'snapshot' => $snapshot, 'failure' => $failure, 'checked_pages' => $checkedPages,
            'passed' => $failure === null && ($state['assertion']['passed'] ?? null) === true, 'control' => $control,
            'frontend' => $frontend, 'hardening' => $hardening, 'performance' => $performance, 'memory_revisits' => $memoryRevisits];
    }

    private function inspectPage(QaRun $run, string $session, string $url, array $sectors): array
    {
        try {
            $observation = $this->browser->act($session, ['tool' => 'inspect_qa', 'sectors' => $sectors]);
        } catch (RuntimeException) {
            $observation = [];
        }
        $this->assertActive($run);
        if (($observation['snapshot']['url'] ?? null) !== $url) {
            $observation = [];
        }
        $rules = app(RuleExecution::class);
        $rules->frontend($run, $observation['frontend'] ?? [], $url);
        $rules->hardening($run, $observation['hardening'] ?? [], $run->project->target_mode, $url);
        $review = app(WebsiteReview::class)->summarize($observation, $run->project->target_mode, $this->previewArtifact($observation), $sectors);
        $rules->performance($run, $review['performance']['metrics'] ?? [], $url);
        foreach ($review['findings'] as $finding) {
            $run->findings()->create([...$finding, 'evidence' => [...$finding['evidence'], 'url' => $url]]);
        }
        if ($review['frontend']['status'] === 'reviewed') {
            app(RunActivityFeed::class)->recordStage('audit', 'Audited desktop & mobile layout, accessibility, and security', $url, 'Frontend & hardening');
            $this->step($run, 'observe', 'Checked desktop and mobile layout and accessibility signals.', [
                'message' => 'frontend_scan', ...$this->browserStepData($observation), 'viewports' => $review['frontend']['viewports'],
            ]);
        }

        return [...$review, 'snapshot' => $observation['snapshot'] ?? null];
    }

    private function automaticSource(?string $sourceSha, array $snapshot): ?string
    {
        $observedSha = $snapshot['source_sha'] ?? null;
        if ($sourceSha && $observedSha && $sourceSha !== $observedSha) {
            throw new RuntimeException('The target source commit changed during the check. Start a new run on a stable deployment.');
        }

        return $sourceSha ?? $observedSha;
    }

    /**
     * @return array{recheck_issues?: array<string, true>, recheck_passed?: array<string, true>, yet_to_test?: array<string, true>, already_passed?: array<string, true>}
     */
    private function commitLinkPriority(QaRun $run, ?string $sourceSha): array
    {
        $context = app(ProjectQaMemory::class)->commitAwareContext($run, $sourceSha);
        $alreadyPassed = [];
        foreach ($context['already_passed_this_commit'] ?? [] as $item) {
            if (is_string($item['url'] ?? null)) {
                $alreadyPassed[$item['url']] = true;
            }
        }

        $recheckIssues = [];
        $recheckPassed = [];
        foreach ($context['needs_recheck_for_new_commit'] ?? [] as $item) {
            $url = $item['url'] ?? null;
            if (! is_string($url) || isset($alreadyPassed[$url])) {
                continue;
            }
            if (in_array($item['prior_outcome'] ?? null, ['diagnosed', 'fixed', 'failed'], true)) {
                $recheckIssues[$url] = true;
            } else {
                $recheckPassed[$url] = true;
            }
        }

        $yetToTest = [];
        foreach ($context['yet_to_be_tested'] ?? [] as $item) {
            $url = $item['url'] ?? null;
            if (is_string($url) && ! isset($alreadyPassed[$url])) {
                $yetToTest[$url] = true;
            }
        }

        return [
            'recheck_issues' => $recheckIssues,
            'recheck_passed' => $recheckPassed,
            'yet_to_test' => $yetToTest,
            'already_passed' => $alreadyPassed,
        ];
    }

    /**
     * @param  array<string, true>  $knownRegressions
     * @param  array{recheck_issues?: array<string, true>, recheck_passed?: array<string, true>, yet_to_test?: array<string, true>, already_passed?: array<string, true>}  $commitPriority
     * @return array{url: string, label: string, target: array}|null
     */
    private function nextAutomaticLink(array $snapshot, string $origin, array $visited, ?string $guidance, array $knownRegressions, array $commitPriority = []): ?array
    {
        $terms = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($guidance ?? ''), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = array_slice(array_unique(array_filter($terms, fn (string $term): bool => mb_strlen($term) >= 4)), 0, 20);
        $recheckIssues = $commitPriority['recheck_issues'] ?? [];
        $recheckPassed = $commitPriority['recheck_passed'] ?? [];
        $yetToTest = $commitPriority['yet_to_test'] ?? [];
        $alreadyPassed = $commitPriority['already_passed'] ?? [];
        $hasCommitMemory = $recheckIssues !== [] || $recheckPassed !== [] || $yetToTest !== [] || $alreadyPassed !== [];
        $bestLink = null;
        $bestScore = -1;
        foreach ($snapshot['elements'] ?? [] as $element) {
            $url = $element['read_only_url'] ?? null;
            if (($element['tag'] ?? null) !== 'a' || ($element['disabled'] ?? false) || ! is_string($url)
                || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || in_array($url, $visited, true)) {
                continue;
            }
            $parts = parse_url($url);
            if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || $this->targets->origin($url) !== $origin) {
                continue;
            }

            $label = mb_substr(trim((string) (($element['label'] ?? '') ?: ($element['text'] ?? ''))), 0, 100);
            $text = mb_strtolower($label.' '.rawurldecode($parts['path'] ?? ''));
            if (isset($knownRegressions[$url])) {
                return ['url' => $url, 'label' => $label, 'target' => array_intersect_key($element, array_flip(['id', 'tag', 'role', 'label', 'text', 'type']))];
            }
            $tier = match (true) {
                isset($recheckIssues[$url]) => 4000,
                isset($recheckPassed[$url]) => 3000,
                isset($yetToTest[$url]) => 2000,
                ! isset($alreadyPassed[$url]) => 1000,
                default => 0,
            };
            $termScore = count(array_filter($terms, fn (string $term): bool => str_contains($text, $term)));
            $score = $tier + ($termScore * 10);
            if ($score > $bestScore) {
                $bestLink = ['url' => $url, 'label' => $label, 'target' => array_intersect_key($element, array_flip(['id', 'tag', 'role', 'label', 'text', 'type']))];
                $bestScore = $score;
            }
            if ($terms === [] && $knownRegressions === [] && ! $hasCommitMemory) {
                break;
            }
        }

        return $bestLink;
    }

    /**
     * @return array{network_errors: list<array{url: string, status: int}>, assertion: ?array, url: string, artifact: ?string, method: 'GET', document_status: int}|null
     */
    private function observeAutomaticFailure(QaRun $run, array $state, bool $followedLink): ?array
    {
        $snapshot = $state['snapshot'];
        $status = $snapshot['document_status'] ?? null;
        app(RuleExecution::class)->document($run, $snapshot);
        if (! is_int($status) || (! in_array($status, [404, 410], true) && ($status < 500 || $status > 599))) {
            return null;
        }
        $url = $snapshot['url'] ?? $run->project->website_url;
        $serverError = $status >= 500;
        $failure = ['network_errors' => [['url' => $url, 'status' => $status]], 'assertion' => $state['assertion'] ?? null,
            'url' => $url, 'artifact' => $this->previewArtifact($state), 'method' => 'GET', 'document_status' => $status];
        $sector = $serverError ? 'backend' : 'ux';
        if (! $run->advanced || in_array($sector, $run->qaSectors(), true)) {
            $run->findings()->create([
                'title' => $serverError ? 'A server error interrupted the browser check' : ($followedLink ? 'A link led to a missing page' : 'The starting page could not be found'),
                'severity' => $serverError ? 'high' : 'medium', 'status' => 'observed', 'expected' => $run->expected_behavior,
                'actual' => 'The page responded with HTTP '.$status.'.', 'evidence' => [...$failure, 'sector' => $sector,
                    'rule' => isset($run->report['setup'])
                        ? ($serverError || ! $followedLink ? 'backend.page-http-response' : 'ux.visible-link-destination')
                        : ($serverError ? 'document_server_error' : 'missing_document'),
                    'remediation' => $serverError ? 'Review sanitized server logs for this route and verify a fix in staging.' : 'Review the route and the displayed navigation link, then check that the intended page loads.'],
            ]);
        }

        return $failure;
    }

    private function completeAutomaticJourney(QaRun $run, array $journey, array $artifacts, ?array $audit = null, array $sourceReport = []): void
    {
        $snapshot = $journey['snapshot'];
        $failure = $journey['failure'];
        $checkedPages = $journey['checked_pages'];
        $report = ['actions' => $journey['actions'], 'checked_pages' => $checkedPages, 'passed_assertions' => count($checkedPages),
            'artifacts' => $artifacts, 'coverage' => $audit === null ? self::AUTOMATIC_COVERAGE : self::ADVANCED_COVERAGE,
            ...($journey['memory_revisits'] > 0 ? ['project_memory' => ['revisited_pages' => $journey['memory_revisits']]] : []),
            ...($audit !== null ? ['audit' => $audit, 'rule_guide' => $run->report['rule_guide'] ?? []] : []), ...$sourceReport];
        if ($failure === null && $run->run_mode === QaRun::CHECK_AND_FIX && filled($run->project->repository_url)) {
            $repairable = $this->repairableFindings($run);
            if ($repairable !== []) {
                $primary = $repairable[0];
                $this->updateActive($run, ['report' => [...$report, 'failure' => [
                    'kind' => 'guided_behavior', 'url' => $primary['url'] ?? $run->project->website_url,
                    'title' => $primary['title'], 'expected' => $primary['expected'], 'observed' => $primary['observed'],
                    'related_failures' => array_slice($repairable, 1, 5),
                ]]]);
                $this->repair($run, [], $snapshot, [], []);

                return;
            }
        }
        if ($failure === null) {
            if ($audit !== null) {
                $reportReady = $run->findings()->exists() || ! $journey['passed'] || ! $this->completeSectorCoverage($audit);
                $this->finish($run, $reportReady ? 'report_ready' : 'completed', [...$report, 'message' => 'advanced_complete',
                    'summary' => 'The review has finished. See the findings and the coverage for each check.']);

                return;
            }
            if ($journey['passed']) {
                $this->finish($run, 'completed', [...$report, 'message' => 'completed', 'summary' => 'The sampled pages loaded successfully and displayed visible content.']);
            } else {
                $this->finish($run, 'blocked', [...$report, 'message' => 'blocked', 'summary' => 'The browser could not verify a successful response with visible content for every checked page.']);
            }

            return;
        }

        $report['failure'] = $failure;
        $status = $failure['document_status'];
        $observedMissingLink = in_array($status, [404, 410], true) && $checkedPages !== [];
        $suggestSourceRepair = $observedMissingLink || ($status >= 500 && ! in_array($status, [502, 503, 504], true));
        $suggestSourceRepair = $suggestSourceRepair && (! $run->advanced || in_array($observedMissingLink ? 'ux' : 'backend', $run->qaSectors(), true));
        if (blank($run->project->repository_url) || $run->run_mode === QaRun::CHECKS_ONLY || ! $suggestSourceRepair) {
            $this->finish($run, 'report_ready', [...$report, 'message' => 'http_status', 'summary' => 'The website returned HTTP '.$status.' during the browser check. The report contains the recorded steps and available evidence.']);

            return;
        }

        $this->updateActive($run, ['report' => $report]);
        $this->repair($run, $journey['actions'], $snapshot, [], [], $journey['control']);
    }

    private function completeSectorCoverage(array $audit): bool
    {
        return collect($audit['sectors'])->contains('status', 'reviewed')
            && collect($audit['sectors'])->every(static fn (array $sector): bool => in_array($sector['status'], ['disabled', 'reviewed', 'empty'], true));
    }

    private function previewArtifact(array $state): ?string
    {
        $artifact = $state['preview_artifact'] ?? null;

        return is_string($artifact) && preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $artifact) === 1 ? $artifact : null;
    }

    private function browserStepData(array $state): array
    {
        $artifact = $this->previewArtifact($state);
        $status = $state['snapshot']['document_status'] ?? null;

        return ['url' => $state['snapshot']['url'] ?? '', 'assertion' => $state['assertion'] ?? null,
            ...(is_int($status) ? ['document_status' => $status] : []),
            ...($artifact !== null ? ['preview_artifact' => $artifact] : [])];
    }

    private function repair(QaRun $run, array $actions, array $snapshot, array $formSnapshot, array $identity, array $automaticControl = []): void
    {
        $project = $run->project;
        $guidedFailure = ($run->report['failure']['kind'] ?? null) === 'guided_behavior';
        $reference = $run->report['source_reference'] ?? null;
        $origin = $reference['origin'] ?? null;
        if (in_array($origin, ['conflict', 'unauthorized'], true)) {
            $this->finish($run, 'blocked', array_merge($run->report, [
                'summary' => $origin === 'unauthorized' ? __('repository-access.denied') : 'The configured deployment commit does not match the website source header, or is not a full Git commit SHA.',
            ]));

            return;
        }
        $sha = $reference['sha'] ?? ($project->deployed_sha ?: ($snapshot['source_sha'] ?? null));
        if (! $sha) {
            $this->finish($run, 'needs_configuration', array_merge($run->report, [
                'summary' => 'A finding was saved. Supply the website deployed commit under Advanced setup, or expose X-AutoQA-Commit, to diagnose matching source safely.',
            ]));

            return;
        }
        if (! preg_match('/\A[0-9a-f]{40}\z/i', $sha) || ($project->deployed_sha && ! empty($snapshot['source_sha']) && strcasecmp($sha, $snapshot['source_sha']) !== 0)) {
            $this->finish($run, 'blocked', array_merge($run->report, ['summary' => 'The configured deployment commit does not match the website source header, or is not a full Git commit SHA. Correct the source binding before repairing.']));

            return;
        }
        try {
            app(RepositoryAccess::class)->assertAllowed($project->user, $project->repository_url);
        } catch (AuthorizationException $exception) {
            $this->finish($run, 'blocked', array_merge($run->report, ['summary' => $exception->getMessage()]));

            return;
        }
        $reserved = [];
        if ($guidedFailure) {
            $pending = $this->pendingRepairPaths($run, $reference['branch'] ?? $project->base_branch);
            $reserved = array_keys($pending['paths']);
            if ($reserved !== [] || $pending['incomplete']) {
                $this->updateActive($run, ['report' => [...$run->report, 'reserved_patch_paths' => $reserved, 'pending_repairs' => $pending]]);
                if ($reserved !== []) {
                    $this->step($run, 'diagnosis', 'Files in open pull requests are reserved. Looking for a separate repair.', ['paths' => $reserved]);
                }
            }
        }
        if ($run->automatic) {
            if (! $this->userModel($project)->ready()) {
                $this->finish($run, 'needs_configuration', array_merge($run->report, [
                    'repair_outcome' => ['code' => 'model_unavailable', 'detail' => __('qa-workflow.repair_reasons.model_unavailable')],
                    'summary' => 'The finding is saved. Choose a model connection in Settings to propose a source repair.',
                ]));

                return;
            }
        }
        $this->updateActive($run, ['status' => 'diagnosing', 'base_sha' => $sha]);
        $this->recordProgress($run, 'diagnosing_repairing', 'Diagnosing observed findings and drafting a source repair.', 72);
        if ($run->automatic) {
            $this->step($run, 'diagnosis', 'Looking for the source of the observed page error.', ['message' => 'source_review']);
        }
        if (isset($run->report['setup'])) {
            $this->repairWithTools($run, $sha, $reference, $actions, $automaticControl, $reserved);

            return;
        }

        $repository = $origin === 'github_latest' ? null : $this->github->inspectRepository($project->repository_url);
        $tree = $this->github->repositoryTree($project->repository_url, $sha);
        $fileLimit = $guidedFailure ? 128_000 : 32_000;
        $provider = $project->user->model_provider ?: ModelClient::DEFAULT_PROVIDER;
        $expandedContext = $guidedFailure && in_array($provider, ['server_gemini', 'gemini'], true);
        $sourceLimit = $expandedContext ? 512_000 : 196_608;
        $candidates = array_values(array_filter($tree, fn ($file) => ($file['size'] ?? PHP_INT_MAX) <= $fileLimit));
        if ($guidedFailure) {
            $failure = $run->report['failure'];
            $repairable = array_filter($candidates, static fn (array $file): bool => ! preg_match('~^resources/(?:css|js)/~', $file['path'])
                && ! in_array($file['path'], $reserved, true));
            $ranked = GuidedProjectSource::rank($repairable, implode(' ', array_filter([
                $failure['url'] ?? null, $failure['title'], $failure['expected'], $failure['observed'],
                $failure['suggested_code_fix'] ?? null, $run->guidance,
            ])));
            $byPath = array_column($candidates, null, 'path');
            $candidates = array_map(static fn (string $path): array => $byPath[$path], $ranked);
        }
        $memory = app(ProjectQaMemory::class)->diagnosisContext($run, array_column($candidates, 'path'));
        $relatedFiles = $memory['related_source_files'] ?? [];
        if ($relatedFiles !== []) {
            $candidatesByPath = array_column($candidates, null, 'path');
            $candidates = array_values(array_intersect_key($candidatesByPath, array_flip($relatedFiles)) + $candidatesByPath);
        }
        $candidatePaths = array_column($candidates, 'path');
        if ($guidedFailure) {
            $paths = [];
            $remaining = $sourceLimit;
            $pathLimit = $expandedContext ? 10 : 3;
            foreach ($candidates as $candidate) {
                if (count($paths) >= $pathLimit) {
                    break;
                }
                if ($candidate['size'] <= $remaining) {
                    $paths[] = $candidate['path'];
                    $remaining -= $candidate['size'];
                }
            }
        } else {
            $selection = $this->userModel($project)->decide('Choose up to four existing source files relevant to the failed journey from this repository tree. Return {files:[path,...]}. Do not invent file names. Project memory is a prioritization hint and must be confirmed against current evidence.',
                ['goal' => $run->goal, 'failure' => $run->report['failure'], 'tree' => array_slice($candidates, 0, 150),
                    ...($memory === [] ? [] : ['project_memory' => $memory])], null, QaDecisionSchemas::sourceSelection());
            if (! is_array($selection['files'] ?? null)) {
                throw new RuntimeException('The model did not select valid source files.');
            }
            $paths = array_slice(array_values(array_intersect(array_filter($selection['files'], 'is_string'), $candidatePaths)), 0, 4);
        }
        if (! $paths && $reserved !== []) {
            $this->finish($run, 'report_ready', [...$run->report, 'repair_outcome' => ['code' => 'pending_changes',
                'detail' => 'The relevant source files are already in open pull requests. Their proposals are available for review.']]);

            return;
        }
        if (! $paths) {
            throw new RuntimeException('The agent could not identify relevant source files. The finding is preserved for review.');
        }
        $source = $this->github->readFiles($project->repository_url, $sha, $paths);
        $sourceBytes = array_sum(array_map('strlen', $source));
        if (! $source || array_filter($source, fn ($text) => strlen($text) > $fileLimit) || $sourceBytes > $sourceLimit) {
            throw new RuntimeException('The selected source is too large for automated repair. The finding is available for review.');
        }
        $context = $source;
        $patchInstruction = 'Diagnose the observed failure using the expected behavior and source. Return {diagnosis:string,patch_files:{path:complete_new_file_text},regression_test:string}. patch_files must include the complete contents of the changed application file or files AND the complete contents of one new tests/Feature/*Test.php regression test. regression_test is the relative path to that new test, never its source text. Change at most four small app/resources/views/routes files and add only that new test. Write a PHPUnit class extending Tests\\TestCase with test_ methods, following the target source and existing validation. Keep default Laravel exception handling so the baseline failure is an assertion about expected behavior, not an uncaught setup or runtime error. Keep expected behavior and existing tests unchanged. If uncertain return {diagnosis:string,patch_files:{},regression_test:""}.';
        if ($guidedFailure) {
            $this->step($run, 'diagnosis', 'Preparing a change for the reproduced guided scenario.', [
                'message' => 'patch_preparation', 'source_files' => array_keys($source), 'source_bytes' => $sourceBytes,
            ]);
        } elseif ($run->automatic) {
            $patchInstruction .= ' The automatic check observed a normal GET request. Reproduce the exact observed page path in the regression, including navigation through a failing link if relevant. Do not submit forms, invent input cases, or change behavior the check did not observe.';
            $this->step($run, 'diagnosis', 'Preparing a patch and a test for the observed failure.', ['message' => 'patch_preparation']);
        } else {
            $patchInstruction .= ' Use qa_identity as valid synthetic test data with matching password and confirmation when those fields are required; obey the existing validation rules and requested omissions. Keep optional inputs unspecified unless the goal requires them.';
        }
        if ($run->advanced) {
            $patchInstruction .= ' The QA rule references are review guidance. Base the diagnosis on the observed behavior and source.';
        }
        if ($memory !== []) {
            $patchInstruction .= ' Project memory contains earlier ordinary page failures, not fresh evidence. Verify all assumptions using this run and repair only the currently observed problem.';
        }
        $repairContext = ['expected_behavior' => $guidedFailure ? $run->report['failure']['expected'] : $run->expected_behavior, 'failure' => $run->report['failure'], 'source' => $context,
            ...($run->automatic ? ['observed_browser_actions' => $this->modelHistory($actions)] : ['qa_identity' => $identity]),
            ...($memory === [] ? [] : ['project_memory' => $memory]),
            ...($run->advanced ? ['qa_rule_reference' => array_slice($run->report['rule_guide'] ?? [], 0, 6)] : []),
            ...($run->advanced && filled($run->guidance) ? ['operator_focus' => GuidedRunInput::guidance($run->guidance)] : [])];
        $timeout = (int) config('autoqa.model_repair_timeout', 600);
        if ($guidedFailure) {
            try {
                $patch = $this->requestGuidedRepairEdits($project, $repairContext, min($timeout, 210));
            } catch (RuntimeException|InvalidArgumentException $exception) {
                $this->assertActive($run);
                if ($exception->getCode() === 400 || count($repairContext['source']) <= 2) {
                    throw $exception;
                }
                $this->step($run, 'diagnosis', 'Retrying the model with a smaller source context.');
                $repairContext['source'] = array_slice($repairContext['source'], 0, 2, preserve_keys: true);
                $patch = $this->requestGuidedRepairEdits($project, $repairContext, min($timeout, 150));
            }
        } else {
            $patch = $this->userModel($project)->decide($patchInstruction, $repairContext, $timeout, QaDecisionSchemas::repair());
        }
        $files = $patch['patch_files'] ?? [];
        if (! is_array($files) || ! is_string($patch['diagnosis'] ?? null) || strlen($patch['diagnosis']) > 3000) {
            throw new RuntimeException('The agent could not produce a bounded repair proposal. The finding is saved for review.');
        }
        if ($run->automatic && $files === []) {
            $this->finish($run, 'report_ready', array_merge($run->report, ['diagnosis' => $patch['diagnosis'],
                'summary' => 'The finding is saved. The source review did not establish a patch for the observed behavior.']));

            return;
        }
        if (array_intersect(array_keys($files), $reserved) !== []) {
            throw new InvalidArgumentException('The proposed repair overlaps an open pull request.');
        }
        $original = array_fill_keys(array_column($tree, 'path'), 'exists');
        $test = null;
        if ($guidedFailure && ($patch['regression_test'] ?? null) === '') {
            $this->patches->validateBrowserProposal($files, $original);
        } else {
            $test = $this->patches->validate($files, $original);
        }
        foreach ($files as $path => $content) {
            if (! str_starts_with($path, 'tests/') && ! array_key_exists($path, $source)) {
                throw new RuntimeException('A proposed repair changed source that was not read in full. Select that file before repairing it.');
            }
        }
        $this->updateActive($run, ['patch_files' => $files, 'report' => array_merge($run->report, [
            'diagnosis' => $patch['diagnosis'] ?? 'Proposed repair',
            'patch_repository' => $project->repository_url,
            'patch_added_test' => $test,
        ])]);
        $this->step($run, 'diagnosis', $patch['diagnosis'] ?? 'A proposed patch and regression test are ready.', ['files' => array_keys($files)]);
        if ($guidedFailure) {
            if ($test === null) {
                $this->finish($run, 'suggestion_ready', [...$run->report, 'repair_outcome' => ['code' => 'guided_browser_proposal',
                    'detail' => 'The model changed the browser source. Review the diff in Changes and replay the signed-in scenario against the patch.']]);

                return;
            }
            $this->finishGuidedRepair($run, $files, $test, $origin);

            return;
        }
        if ($origin === 'github_latest') {
            $this->finish($run, 'suggestion_ready', [...$run->report, 'summary' => 'The proposal uses the latest GitHub commit. Confirm the deployed SHA to verify and publish the repair.']);

            return;
        }
        if ($project->repair_policy === 'suggest_only') {
            $this->finish($run, 'suggestion_ready', array_merge($run->report, ['summary' => 'The proposed repair is ready to review. No repository changes were published.']));

            return;
        }
        if ($run->automatic && $automaticControl === []) {
            $this->finish($run, 'suggestion_ready', array_merge($run->report, [
                'summary' => 'The patch is saved for review. Verification needs a separate healthy page, which the browser check did not reach.',
            ]));

            return;
        }
        $this->assertActive($run);
        if (! $this->sandbox->ready()) {
            $this->finish($run, 'needs_configuration', array_merge($run->report, ['summary' => 'The patch is saved. Configure an isolated Docker runner image before automated testing and publication.']));

            return;
        }
        if ($run->automatic) {
            $controlActions = $automaticControl;
            if (end($actions)['tool'] !== 'assert_page') {
                $actions[] = ['tool' => 'assert_page', 'url' => $run->report['failure']['url']];
            }
        } else {
            $control = $this->userModel($project)->decide('Plan a normal valid-input browser journey for the same feature using qa_identity as synthetic disposable test data, never operator credentials. Use its field-appropriate name, email, and matching password and confirmation. Leave optional fields unspecified unless the normal control requires a value. Never fill schema placeholder text. Return {actions:[{tool, target:{tag,role,label,text,type},value|key|text|url}...],original_assertion:{tool:assert_text,text}|{tool:assert_url,url}}. Use click/fill/select/press/navigate/assert_text/assert_url only. Locate elements by their exact accessible label or visible text from the observed page; omit IDs. Include at least one deterministic positive assertion for successful normal behavior, and make the final control action assert_text or assert_url. The original_assertion must check the expected successful behavior after repairing the original failed journey, and will be appended to its replay. Do not delete, send messages, buy, pay, or invent guaranteed outcomes. Return empty actions and omit original_assertion if the expected result is unknown.',
                ['goal' => $run->goal, 'expected_behavior' => $run->expected_behavior, 'page' => $formSnapshot, 'original_actions' => $this->modelHistory($actions), 'qa_identity' => $identity], null, QaDecisionSchemas::controlPlan());
            $controlActions = $this->validateControlPlan($control['actions'] ?? []);
            if (is_array($control['original_assertion'] ?? null) && in_array($control['original_assertion']['tool'] ?? '', ['assert_text', 'assert_url'], true)) {
                $actions[] = $this->validateAction($control['original_assertion'], []);
            }
        }
        $this->assertActive($run);
        $this->updateActive($run, ['report' => array_merge($run->report, ['control_actions' => $this->redactActions($controlActions), 'replay_actions' => $this->redactActions($actions)])]);
        $this->updateActive($run, ['status' => 'repairing']);
        if ($run->automatic) {
            $this->step($run, 'diagnosis', 'Comparing the original and patched versions in an isolated runner.', ['message' => 'verification_comparison']);
        }
        $verification = $this->sandbox->verify($run, $files, $test, $actions);
        $this->updateActive($run, ['verification' => $verification]);
        if (! $this->verifiedPatch($run, $sha)) {
            $this->finish($run, 'verification_failed', array_merge($run->report, ['summary' => 'The proposed repair did not pass the required verification. No PR was published.']));

            return;
        }
        $baseBranch = $reference['branch'] ?? ($project->base_branch ?: $repository['default_branch']);
        if ($run->publication_mode === 'review_first') {
            $this->finish($run, 'ready_to_publish', [...$run->report, 'base_branch' => $baseBranch,
                'summary' => __('qa-workflow.review_verified_repair')]);

            return;
        }
        if ($run->run_mode === QaRun::CHECK_AND_FIX) {
            $this->updateActive($run, ['status' => 'publishing', 'report' => [...$run->report, 'base_branch' => $baseBranch]]);
        }
        try {
            $this->publishVerifiedRepair($run, $sha, $baseBranch);
        } catch (RuntimeException|InvalidArgumentException|AuthorizationException $exception) {
            if ($run->run_mode !== QaRun::CHECK_AND_FIX || $run->fresh()->status === 'cancelled') {
                throw $exception;
            }
            $this->finish($run, $run->pr_url ? 'ready_for_review' : 'ready_to_publish', [...$run->report, 'base_branch' => $baseBranch,
                'summary' => __('qa-workflow.review_verified_repair'), 'publication_notice' => __('qa-workflow.publish_retry')]);
        }
    }

    private function repairWithTools(QaRun $run, string $sha, ?array $reference, array $actions, array $control, array $reserved): void
    {
        $project = $run->project;
        $origin = $reference['origin'] ?? null;
        $tree = $this->github->repositoryTree($project->repository_url, $sha);
        $fullReplay = $control !== [] && is_string($run->report['failure']['url'] ?? null);
        if ($fullReplay && (end($actions)['tool'] ?? null) !== 'assert_page') {
            $actions[] = ['tool' => 'assert_page', 'url' => $run->report['failure']['url']];
        }
        $this->updateActive($run, ['report' => [...$run->report, 'patch_repository' => $project->repository_url,
            'control_actions' => $this->redactActions($control),
            'replay_actions' => $this->redactActions($actions),
            'verification_scope' => $fullReplay ? 'full' : 'regression',
        ]]);
        $hasPhpunit = in_array('composer.json', array_column($tree, 'path'), true)
            && array_intersect(['phpunit.xml', 'phpunit.xml.dist'], array_column($tree, 'path')) !== [];
        $remainingChecks = 12;
        $deadline = microtime(true) + max(10, min(3600, (int) config('autoqa.model_repair_timeout', 2400)));
        $runDeadline = Context::getHidden('qa_run_deadline');
        if (is_float($runDeadline)) {
            $deadline = min($deadline, max(microtime(true) + 30.0, $runDeadline - 60.0));
        }
        Context::addHidden('qa_repair_deadline', $deadline);

        $retain = function (array $files, ?string $test, array $findings, bool $verify) use ($run, $sha, $origin, $hasPhpunit, $actions, $fullReplay, $deadline, &$remainingChecks): array {
            $this->assertActive($run);
            $digest = hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
            $candidate = DB::transaction(function () use ($run, $files, $test, $sha, $digest, $findings) {
                $current = QaRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                $this->assertActive($current);
                $candidate = $current->repairCandidates()->firstOrCreate(['digest' => $digest], [
                    'source_sha' => $sha, 'files' => $files, 'finding_ids' => $findings, 'verification' => ['status' => 'pending'],
                ]);
                $this->updateActive($run, ['patch_files' => $files, 'verification' => $candidate->verification,
                    'report' => [...$current->report, 'candidate_digest' => $digest, 'candidate_id' => $candidate->id, 'patch_added_test' => $test, 'attempted_findings' => $findings]]);
                if ($candidate->wasRecentlyCreated) {
                    RunDiagnostics::event($run, 'proposal', 'retained', ['candidate_digest' => $digest, 'finding_count' => count($findings)]);
                }

                return $candidate;
            });
            $verification = $candidate->verification;
            if ($verify && $verification['status'] === 'pending') {
                $code = match (true) {
                    $origin === 'github_latest' => 'source_unconfirmed',
                    ! $hasPhpunit => 'no_supported_regression',
                    $test === null => 'regression_required',
                    ! $this->sandbox->ready() => 'runner_unavailable',
                    $remainingChecks <= 0 || $deadline - microtime(true) < 10 => 'verification_budget',
                    default => null,
                };
                if ($code === null) {
                    $remainingChecks--;
                    $this->updateActive($run, ['status' => 'repairing']);
                    $this->recordProgress($run, 'verifying_publishing', 'Verifying proposed repair in isolated sandbox.', 86);
                    try {
                        $verification = $this->sandbox->verify($run, $files, $test, $fullReplay ? $actions : []);
                    } catch (RuntimeException|InvalidArgumentException) {
                        $verification = ['passed' => false, 'message' => __('qa-workflow.verification_interrupted')];
                    }
                    $this->assertActive($run);
                    $verification['status'] = match (true) {
                        ($verification['passed'] ?? false) === true => 'passed',
                        ($verification['regression_passed'] ?? false) === true => 'regression_passed',
                        default => 'failed',
                    };
                } else {
                    $verification = ['status' => 'unavailable', 'code' => $code, 'message' => __('qa-workflow.repair_reasons.'.$code)];
                }
                $candidate->update(['verification' => $verification]);
                $this->updateActive($run, ['verification' => $verification]);
                RunDiagnostics::event($run, 'verification', $verification['status'], [
                    'reason' => $verification['code'] ?? null,
                    'gate' => $verification['failure_stage'] ?? null,
                    'candidate_digest' => $digest,
                    'gates' => array_intersect_key($verification, array_flip(['baseline_suite', 'baseline_regression_assertion',
                        'patched_regression', 'patched_suite', 'original_replay', 'control_replay'])),
                ]);
            }

            return array_intersect_key($verification, array_flip(['status', 'code', 'failure_stage', 'baseline_suite', 'baseline_regression_assertion',
                'patched_regression', 'patched_suite', 'original_replay', 'control_replay', 'regression_passed']))
                + (empty($verification['checks']) ? [] : [
                    'checks' => array_map(fn (array $check): array => array_intersect_key($check, array_flip(['tests', 'failures', 'errors', 'skipped', 'assertions'])), $verification['checks']),
                ]);
        };
        $result = app(NativeRepair::class)->propose($run, $this->userModel($project), $tree, $reserved, fn () => $this->assertActive($run), $retain, $deadline);
        if ($result['files'] === []) {
            $reason = $result['reason'];
            $this->finish($run, 'report_ready', [...$run->report, 'diagnosis' => $result['diagnosis'],
                'repair_outcome' => ['code' => $reason, 'detail' => __('qa-workflow.repair_reasons.'.$reason)]]);

            return;
        }

        $state = $retain($result['files'], $result['test'], $result['attempted'], true);
        $sandboxChecks = $result['sandbox_checks'] ?? [];
        $finalDigest = hash('sha256', json_encode($result['files'], JSON_THROW_ON_ERROR));
        $finalDigestChecks = array_values(array_filter(
            $sandboxChecks,
            static fn (array $check): bool => ($check['digest'] ?? null) === $finalDigest,
        ));
        $checksToEvaluate = $finalDigestChecks !== []
            ? $finalDigestChecks
            : array_values(array_filter($sandboxChecks, static fn (array $check): bool => ! array_key_exists('digest', $check) || $check['digest'] === null));
        if ($checksToEvaluate === [] && $sandboxChecks !== []) {
            // Fall back to the latest outcome per distinct command if files changed slightly (e.g., auto-captured lockfile).
            $latestByCommand = [];
            foreach ($sandboxChecks as $check) {
                $latestByCommand[(string) ($check['command'] ?? '')] = $check;
            }
            $checksToEvaluate = array_values($latestByCommand);
        }
        $sandboxVerified = $checksToEvaluate !== []
            && array_all($checksToEvaluate, static fn (array $check): bool => ($check['ok'] ?? false) === true);
        if ($sandboxChecks !== []) {
            $passedCount = count(array_filter($checksToEvaluate !== [] ? $checksToEvaluate : $sandboxChecks, static fn (array $check): bool => ($check['ok'] ?? false) === true));
            $totalCount = count($checksToEvaluate !== [] ? $checksToEvaluate : $sandboxChecks);
            $updatedVerification = [
                ...(is_array($run->verification) ? $run->verification : []),
                'sandbox_checks' => $sandboxChecks,
                'sandbox_verified' => $sandboxVerified,
            ];
            if (($updatedVerification['status'] ?? null) === 'unavailable' || ($updatedVerification['status'] ?? null) === null) {
                if ($sandboxVerified) {
                    $updatedVerification['status'] = 'sandbox_passed';
                    $updatedVerification['message'] = 'All '.$passedCount.' interactive sandbox check(s) passed against the final proposed repair.';
                } else {
                    $updatedVerification['status'] = 'sandbox_failed';
                    $updatedVerification['message'] = $passedCount.' of '.$totalCount.' interactive sandbox check(s) passed; inspect the sandbox output below before publishing.';
                }
            }
            $this->updateActive($run, ['verification' => $updatedVerification]);
            if (is_int($run->report['candidate_id'] ?? null)) {
                $run->repairCandidates()->whereKey($run->report['candidate_id'])->update(['verification' => $updatedVerification]);
            }
        }
        $findings = $run->findings()->get(['id', 'evidence']);
        $verified = $this->verifiedPatch($run, $sha);
        $failure = $run->report['failure'] ?? [];
        $statusMatchedFindings = $verified && is_int($failure['document_status'] ?? null)
            ? $findings->filter(fn ($finding): bool => ($finding->evidence['url'] ?? null) === ($failure['url'] ?? null)
                && ($finding->evidence['document_status'] ?? null) === $failure['document_status'])->pluck('id')->all()
            : [];
        $candidateAddressed = ($verified || $sandboxVerified)
            ? array_values(array_intersect($findings->pluck('id')->all(), $result['addressed'] !== [] ? $result['addressed'] : $result['attempted']))
            : [];
        $verifiedFindings = array_values(array_unique([...$statusMatchedFindings, ...$candidateAddressed]));
        $report = [...$run->report,
            'diagnosis' => $result['diagnosis'],
            'attempted_findings' => $result['attempted'],
            'proposal_targets' => $result['addressed'],
            'unfixable_findings' => $result['unfixable'] ?? [],
            'verified_findings' => $verifiedFindings,
            'remaining_findings' => array_values(array_diff($findings->pluck('id')->all(), $verifiedFindings)),
            'repair_outcome' => ['code' => $sandboxVerified && ! $verified ? 'sandbox_passed' : ($state['code'] ?? $state['status']), 'detail' => $run->verification['message'] ?? __('qa-workflow.verification_interrupted')],
        ];
        $baseBranch = $reference['branch'] ?? $project->base_branch;
        if (is_string($baseBranch) && $baseBranch !== '') {
            $report['base_branch'] = $baseBranch;
        }
        $this->updateActive($run, ['report' => $report]);
        $autoPublishReady = ($verified || $sandboxVerified) && $project->repair_policy === 'verified_pr';
        if (! $autoPublishReady) {
            $this->finish($run, $state['status'] === 'failed' ? 'verification_failed' : 'suggestion_ready', $report);

            return;
        }

        $base = $baseBranch ?? $this->github->inspectRepository($project->repository_url)['default_branch'];
        if ($run->publication_mode === 'review_first') {
            $this->finish($run, 'ready_to_publish', [...$report, 'base_branch' => $base, 'summary' => __('qa-workflow.review_verified_repair')]);

            return;
        }

        $this->updateActive($run, ['status' => 'publishing', 'report' => [...$report, 'base_branch' => $base]]);
        $this->recordProgress($run, 'verifying_publishing', 'Publishing verified pull request on GitHub.', 94);
        try {
            $this->publishVerifiedRepair($run, $sha, $base);
        } catch (RuntimeException|InvalidArgumentException|AuthorizationException) {
            $this->assertActive($run);
            $this->finish($run, $run->pr_url ? 'ready_for_review' : 'ready_to_publish',
                [...$run->report, 'publication_notice' => __('qa-workflow.publish_retry')]);
        }
    }

    /** @return array{paths: array<string, int>, incomplete: bool} */
    private function pendingRepairPaths(QaRun $run, ?string $branch): array
    {
        $repository = $run->project->repository_url;
        $paths = [];
        $incomplete = false;
        try {
            $open = $this->github->listPullRequests($repository);
        } catch (RuntimeException|InvalidArgumentException) {
            $open = ['items' => [], 'has_more' => true];
        }
        $pulls = array_values(array_filter($open['items'], fn (array $pull): bool => blank($branch) || $pull['base_ref'] === $branch));
        $incomplete = $open['has_more'] || count($pulls) > 8;
        $inspected = [];
        foreach (array_slice($pulls, 0, 8) as $pull) {
            try {
                $changes = $this->github->listPullRequestFiles($repository, $pull['number']);
                foreach ($changes['files'] as $file) {
                    $paths[$file['path']] = $pull['number'];
                    if (is_string($file['previous_path'] ?? null)) {
                        $paths[$file['previous_path']] = $pull['number'];
                    }
                }
                $incomplete = $incomplete || $changes['truncated'];
                $inspected[$pull['number']] = ! $changes['truncated'];
            } catch (RuntimeException|InvalidArgumentException) {
                $incomplete = true;
            }
        }
        if ($incomplete) {
            $fullName = RepositoryUrl::parse($repository)['full_name'];
            foreach ($run->project->runs()->whereKeyNot($run->id)->whereNotNull('pr_url')->latest('id')->limit(12)->get(['pr_url', 'patch_files']) as $prior) {
                if (preg_match('~\Ahttps://github\.com/'.preg_quote($fullName, '~').'/pull/([1-9][0-9]*)\z~iD', $prior->pr_url, $match)
                    && ! ($inspected[(int) $match[1]] ?? false)) {
                    foreach (array_keys($prior->patch_files ?? []) as $path) {
                        $paths[$path] ??= (int) $match[1];
                    }
                }
            }
        }

        return ['paths' => $paths, 'incomplete' => $incomplete];
    }

    private function userModel(Project $project): ModelClient
    {
        return $this->runModel ??= $this->model->forUser($project->user);
    }

    private function requestGuidedRepairEdits(Project $project, array $context, int $timeout): array
    {
        $response = $this->userModel($project)->decide('Synthesize repairs for the observed ordinary QA defects in order of severity and evidence. Treat the browser report’s suggested fix as a hypothesis to verify against the pinned source. Decline changes with insufficient evidence. Return edits with an existing path, a short literal before snippet that occurs exactly once, and an after snippet. Never send full replacement files. For a change limited to directly served public JavaScript or CSS, return empty regression_test and regression_source if the behavior requires a browser regression. For PHP include one new Laravel PHPUnit feature test as regression_source, using synthetic fixtures and an assertion that fails on the original behavior. Preserve authentication, permissions, and existing tests.',
            array_intersect_key($context, array_flip(['expected_behavior', 'failure', 'source'])), $timeout, QaDecisionSchemas::repairEdits());
        $edits = $response['edits'] ?? null;
        $test = $response['regression_test'] ?? null;
        $testSource = $response['regression_source'] ?? null;
        if (! is_array($edits) || ! array_is_list($edits) || count($edits) < 1 || count($edits) > 24
            || ! is_string($test) || ! is_string($testSource) || ($test === '' ? $testSource !== '' : ! str_starts_with($test, 'tests/Feature/') || $testSource === '')) {
            throw new InvalidArgumentException('The model did not return a valid source edit and regression test.');
        }
        $files = [];
        foreach ($edits as $edit) {
            $path = $edit['path'] ?? null;
            $before = $edit['before'] ?? null;
            $after = $edit['after'] ?? null;
            if (! is_string($path) || ! isset($context['source'][$path]) || ! is_string($before) || $before === '' || ! is_string($after)
                || $before === $after || strlen($before) > 32_000 || strlen($after) > 64_000) {
                throw new InvalidArgumentException('The model selected an invalid source edit.');
            }
            $content = $files[$path] ?? $context['source'][$path];
            if (substr_count($content, $before) !== 1) {
                throw new InvalidArgumentException('The previous source snippet was absent or ambiguous.');
            }
            $files[$path] = str_replace($before, $after, $content);
        }
        $files = array_filter($files, fn (string $content, string $path): bool => $content !== $context['source'][$path], ARRAY_FILTER_USE_BOTH);
        if ($files === []) {
            throw new InvalidArgumentException('The proposed edits left the source unchanged.');
        }

        if ($test !== '') {
            $files[$test] = $testSource;
        }

        return ['diagnosis' => $response['diagnosis'] ?? null, 'patch_files' => $files, 'regression_test' => $test];
    }

    private function finishGuidedRepair(QaRun $run, array $files, string $test, ?string $origin): void
    {
        if ($origin === 'github_latest' || ! $this->sandbox->ready()) {
            $this->finish($run, 'suggestion_ready', [...$run->report, 'repair_outcome' => ['code' => 'guided_proposal',
                'detail' => $origin === 'github_latest'
                    ? 'The proposal is available in Changes. Match the deployed commit to enable isolated verification.'
                    : 'The proposal is available in Changes. Configure the isolated runner to verify the regression.']]);

            return;
        }

        $this->assertActive($run);
        $this->updateActive($run, ['status' => 'repairing']);
        $this->step($run, 'diagnosis', 'Comparing the guided regression against the original and patched source.');
        $verification = $this->sandbox->verify($run, $files, $test, []);
        $this->updateActive($run, ['verification' => $verification]);
        $regressionPassed = ($verification['regression_passed'] ?? false) === true;
        $this->finish($run, $regressionPassed ? 'suggestion_ready' : 'verification_failed', [...$run->report,
            'repair_outcome' => ['code' => $regressionPassed ? 'guided_regression_passed' : 'guided_regression_failed',
                'detail' => $regressionPassed
                    ? 'The isolated regression reproduced the failure on the original source and passed with the fix. The signed-in browser replay still requires review.'
                    : 'The isolated regression could not establish the fix. See verification details.']]);
    }

    private function verifiedPatch(QaRun $run, string $sha): bool
    {
        return $run->hasVerifiedPatch($sha);
    }

    private function publishReviewedRepair(QaRun $run): void
    {
        $started = QaRun::query()->whereKey($run->id)->where('status', 'publication_queued')->update(['status' => 'publishing']);
        if ($started === 0) {
            return;
        }
        $run->refresh();
        $project = $run->project;
        $sha = $run->base_sha;
        $fallbackStatus = is_string($run->report['previous_status_before_publish'] ?? null)
            && in_array($run->report['previous_status_before_publish'], RepairPublication::PUBLISHABLE_STATUSES, true)
            ? $run->report['previous_status_before_publish']
            : 'ready_to_publish';
        $branch = $run->report['base_branch'] ?? $project->base_branch;
        try {
            $operatorConfirmed = is_string($run->report['operator_confirmed_at'] ?? null);
            $patchRepo = $run->report['patch_repository'] ?? null;
            if (blank($project->repository_url)
                || (is_string($patchRepo) && $patchRepo !== '' && $project->repository_url !== $patchRepo)
                || (filled($project->base_branch) && is_string($branch) && $branch !== $project->base_branch)
                || (filled($project->deployed_sha) && $sha !== $project->deployed_sha)
                || ! is_string($sha) || empty($run->patch_files)
                || (! $operatorConfirmed && ! $this->verifiedPatch($run, $sha) && ! $run->hasSandboxVerifiedPatch($sha))) {
                throw new RuntimeException(__('qa-workflow.review_publish_unavailable'));
            }
            if (! is_string($branch) || $branch === '') {
                $branch = $this->github->inspectRepository($project->repository_url)['default_branch'] ?? 'main';
            }
            $this->publishVerifiedRepair($run, $sha, $branch);
        } catch (RuntimeException|InvalidArgumentException|AuthorizationException) {
            if ($run->fresh()->status !== 'cancelled') {
                $this->finish($run, $run->pr_url ? 'ready_for_review' : $fallbackStatus, [...$run->report,
                    'publication_notice' => __('qa-workflow.publish_retry')]);
            }
        }
    }

    private function publishVerifiedRepair(QaRun $run, string $sha, string $baseBranch): void
    {
        $project = $run->project;
        $this->assertActive($run);
        RunDiagnostics::event($run, 'publication', 'requested');
        try {
            app(RepositoryAccess::class)->assertCanWrite($project->user->fresh(), $project->repository_url);
            $this->github->assertPublicationAllowed($project->repository_url, $baseBranch, $sha);
        } catch (RuntimeException|InvalidArgumentException|AuthorizationException $exception) {
            RunDiagnostics::event($run, 'publication', 'gate_rejected');
            $fallbackStatus = is_string($run->report['previous_status_before_publish'] ?? null)
                && in_array($run->report['previous_status_before_publish'], RepairPublication::PUBLISHABLE_STATUSES, true)
                ? $run->report['previous_status_before_publish']
                : 'ready_to_publish';
            if ($run->status === 'publishing') {
                $this->finish($run, $fallbackStatus, [...$run->report, 'base_branch' => $baseBranch,
                    'summary' => __('qa-workflow.review_verified_repair'), 'publication_notice' => $exception->getMessage()]);
            } else {
                $this->finish($run, 'blocked', [...$run->report, 'summary' => $exception->getMessage()]);
            }

            return;
        }
        $this->assertActive($run);
        $files = $run->patch_files;
        $selected = $run->report['selected_publish_files'] ?? null;
        if (is_array($selected) && $selected !== []) {
            $subset = array_intersect_key($files, array_flip(array_filter($selected, 'is_string')));
            if ($subset !== []) {
                $files = $subset;
            }
        }
        $branch = 'agent/fix-'.$run->id.'-'.substr(hash('sha256', json_encode($files)), 0, 8);
        $commitSha = $run->report['commit_sha'] ?? null;
        if ($commitSha === null) {
            $retry = ($run->report['publication_attempted'] ?? false) === true;
            if ($run->run_mode === QaRun::CHECK_AND_FIX && ! $retry) {
                $this->updateActive($run, ['report' => [...$run->report, 'publication_attempted' => true]]);
            }
            $arguments = [$project->repository_url, $sha, $branch, $files, 'Repair QA finding #'.$run->id];
            $commitSha = $this->github->commitRepair(...($retry ? [...$arguments, true] : $arguments))['sha'];
        } elseif ($this->github->branchHead($project->repository_url, $branch) !== $commitSha) {
            throw new RuntimeException('The repair branch changed on GitHub. Review the branch before publishing.');
        }
        DB::transaction(function () use ($run, $branch, $commitSha, $baseBranch): void {
            $current = QaRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $current->update(['report' => array_merge($current->report ?? [], ['branch' => $branch, 'commit_sha' => $commitSha, 'base_branch' => $baseBranch])]);
        });
        $run->refresh();
        $this->assertActive($run);
        $finding = $run->report['failure']['document_status'] ?? null;
        $observed = is_int($finding) ? 'The browser recorded HTTP '.$finding.' during the replayed journey.' : $run->findings()->first()?->actual;
        $review = $run->publication_mode === 'auto_merge' ? 'GitHub repository rules govern merge requirements.' : 'Human review is required.';
        $sandboxChecks = $run->verification['sandbox_checks'] ?? [];
        $verificationLine = $this->verifiedPatch($run, $sha)
            ? 'Verification: regression failed on base, passed with patch; existing tests, original browser replay and normal control journey passed.'
            : ($sandboxChecks !== []
                ? 'Verification: '.count($sandboxChecks).' interactive sandbox check(s) executed ('.count(array_filter($sandboxChecks, static fn (array $c): bool => ($c['ok'] ?? false) === true)).' passed).'
                : 'Verification: operator-reviewed repair proposal accepted in TRACE.');
        $body = 'Observed problem: '.$observed."\n\nExpected: ".$run->expected_behavior."\n\nDiagnosis: ".($run->report['diagnosis'] ?? '')."\n\n".$verificationLine."\n\nBase commit: ".$sha."\nRepair commit: ".$commitSha."\n\nCoverage is limited to the recorded tests and journeys. ".$review;
        $pr = $this->github->createDraftPullRequest($project->repository_url, $branch, $baseBranch, 'Repair QA finding #'.$run->id, $body);
        $this->updateActive($run, ['pr_url' => $pr['html_url']]);
        $report = [...$run->report, 'summary' => 'The repair is available as a draft pull request.', 'publication_state' => 'draft'];
        unset($report['publication_notice']);
        if ($run->publication_mode === 'pull_request') {
            try {
                $this->assertActive($run);
                $this->github->markPullRequestReady($project->repository_url, $pr['number'], $commitSha);
                $report['summary'] = __('qa-workflow.pr_opened');
                $report['publication_state'] = 'opened';
            } catch (RuntimeException|InvalidArgumentException) {
                $report['summary'] = __('qa-workflow.pr_opened');
                $report['publication_state'] = 'draft';
            }
        } elseif ($run->publication_mode === 'auto_merge') {
            try {
                $this->assertActive($run);
                $this->github->enableRepairAutoMerge($project->repository_url, $pr['number'], $commitSha, $baseBranch, $sha);
                $report['summary'] = __('qa-workflow.auto_merge_enabled');
                $report['publication_state'] = 'auto_merge_enabled';
            } catch (RuntimeException|InvalidArgumentException $exception) {
                if (str_contains($exception->getMessage(), 'Auto-merge is disabled')) {
                    try {
                        $this->github->markPullRequestReady($project->repository_url, $pr['number'], $commitSha);
                        $merged = $this->github->mergePullRequest($project->repository_url, $pr['number'], $commitSha, $baseBranch, $sha);
                        if (($merged['merged'] ?? false) === true) {
                            $report['summary'] = __('qa-workflow.pr_merged');
                            $report['publication_state'] = 'merged';
                        } else {
                            $report['summary'] = __('qa-workflow.pr_opened');
                            $report['publication_state'] = 'opened';
                            $report['publication_notice'] = __('qa-workflow.auto_merge_unavailable');
                        }
                    } catch (RuntimeException|InvalidArgumentException) {
                        $report['summary'] = __('qa-workflow.pr_opened');
                        $report['publication_state'] = 'opened';
                        $report['publication_notice'] = __('qa-workflow.auto_merge_unavailable');
                    }
                } else {
                    $report['summary'] = __('qa-workflow.pr_opened');
                    $report['publication_state'] = 'opened';
                    $report['publication_notice'] = __('qa-workflow.auto_merge_unavailable');
                }
            }
        }
        $this->finish($run, 'ready_for_review', $report);
    }

    public function validateAction(array $action, array $snapshot): array
    {
        $tool = $action['tool'] ?? '';
        $allowed = ['click', 'fill', 'select', 'press', 'navigate', 'assert_text', 'assert_url', 'finish'];
        if (! in_array($tool, $allowed, true)) {
            throw new RuntimeException('The model requested an unsupported action.');
        }
        $keys = ['tool'];
        if (in_array($tool, ['click', 'fill', 'select'], true)) {
            if (! collect($snapshot['elements'] ?? [])->contains('id', $action['id'] ?? null)) {
                throw new RuntimeException('The model selected an element outside the current page snapshot.');
            }
            $keys[] = 'id';
        }
        $valueKey = match ($tool) {
            'fill', 'select' => 'value', 'press' => 'key', 'navigate', 'assert_url' => 'url', 'assert_text' => 'text', default => null
        };
        if ($valueKey) {
            if (! is_string($action[$valueKey] ?? null) || strlen($action[$valueKey]) > 2000) {
                throw new RuntimeException('Invalid browser action arguments.');
            }
            $keys[] = $valueKey;
        }
        if ($tool === 'assert_text' && (! trim($action['text']) || strlen($action['text']) > 1000)) {
            throw new RuntimeException('A browser assertion needs 1–1000 characters of expected text.');
        }
        if ($tool === 'press' && ! in_array($action['key'], ['Enter', 'Tab', 'Escape', 'Space', 'ArrowDown', 'ArrowUp'], true)) {
            throw new RuntimeException('The requested keyboard action is not permitted.');
        }
        if ($tool === 'finish') {
            if (! in_array($action['outcome'] ?? '', ['passed', 'blocked'], true) || ! is_string($action['summary'] ?? null) || strlen($action['summary']) > 3000) {
                throw new RuntimeException('Invalid completion result.');
            }
            $keys = array_merge($keys, ['outcome', 'summary']);
        }

        return array_intersect_key($action, array_flip($keys));
    }

    private function observeFailure(QaRun $run, string $session, array $result): ?array
    {
        $errors = array_values(array_filter($result['network_errors'] ?? [], fn ($error) => ($error['status'] ?? 0) >= 500));
        $assertionFailed = ($result['assertion']['passed'] ?? null) === false;
        if (! $errors && ! $assertionFailed) {
            return null;
        }
        $evidence = $this->browser->act($session, ['tool' => 'screenshot']);
        $failure = ['network_errors' => $errors, 'assertion' => $result['assertion'] ?? null,
            'url' => $result['snapshot']['url'] ?? $run->project->website_url, 'artifact' => $evidence['artifact'] ?? null];
        $run->findings()->create($this->redactIdentityData(['title' => $errors ? 'A server error interrupted the tested journey' : 'Expected behavior was not observed',
            'severity' => $errors ? 'high' : 'medium', 'status' => 'observed', 'expected' => $run->expected_behavior,
            'actual' => $errors ? 'The target returned HTTP '.($errors[0]['status'] ?? 500).'.' : 'A browser assertion failed.', 'evidence' => $failure]));

        return $failure;
    }

    private function redactActions(array $actions): array
    {
        return $this->redactIdentityData(array_map(function ($action) {
            $target = $action['target'] ?? [];
            if (($action['tool'] ?? '') === 'fill' && (($target['type'] ?? '') === 'password' || preg_match('/password/i', ($target['label'] ?? '').' '.($target['name'] ?? '')))) {
                $action['value'] = '[QA password hidden]';
            }

            return $action;
        }, $actions));
    }

    /** @return array{name: string, email: string, password: string, password_confirmation: string} */
    private function makeQaIdentity(QaRun $run): array
    {
        $this->qaPassword = Str::random(24).'aA1!';

        return ['name' => 'QA Tester', 'email' => 'qa-'.$run->id.'-'.Str::lower(Str::random(16)).'@example.test',
            'password' => $this->qaPassword, 'password_confirmation' => $this->qaPassword];
    }

    private function redactIdentityData(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->redactIdentityData($item), $value);
        }
        if (is_string($value) && $this->qaPassword !== null) {
            return str_replace($this->qaPassword, '[QA password hidden]', $value);
        }

        return $value;
    }

    private function modelHistory(array $actions): array
    {
        return array_map(function (array $action): array {
            unset($action['id']);
            if (is_array($action['target'] ?? null)) {
                unset($action['target']['id']);
            }

            return $action;
        }, $this->redactActions($actions));
    }

    private function isStaleElementDecision(array $decision, array $snapshot): bool
    {
        if (! in_array($decision['tool'] ?? '', ['click', 'fill', 'select'], true)
            || ! is_string($decision['id'] ?? null) || $decision['id'] === '' || strlen($decision['id']) > 2000
            || collect($snapshot['elements'] ?? [])->contains('id', $decision['id'])) {
            return false;
        }
        try {
            $this->validateAction($decision, ['elements' => [['id' => $decision['id']]]]);
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    private function validateControlPlan(mixed $actions): array
    {
        if (! is_array($actions) || count($actions) > 25 || ! $actions) {
            return [];
        }
        $result = [];
        foreach ($actions as $action) {
            if (! is_array($action) || ! in_array($action['tool'] ?? '', ['click', 'fill', 'select', 'press', 'navigate', 'assert_text', 'assert_url'], true)) {
                return [];
            }
            $target = $action['target'] ?? null;
            if (in_array($action['tool'], ['click', 'fill', 'select'], true)) {
                if (! is_array($target) || empty($target['label']) && empty($target['text'])) {
                    return [];
                }
                $target = array_intersect_key($target, array_flip(['tag', 'role', 'label', 'text', 'type']));
                foreach ($target as $value) {
                    if (! is_string($value) || strlen($value) > 2000) {
                        return [];
                    }
                }
                $action['id'] = 'control';
            }
            $validated = $this->validateAction($action, ['elements' => [['id' => 'control']]]);
            unset($validated['id']);
            if ($target) {
                $validated['target'] = $target;
            }
            $result[] = $validated;
        }

        return $result;
    }

    private function updateActive(QaRun $run, array $attributes): void
    {
        if (isset($attributes['report'])) {
            $attributes['report'] += array_intersect_key($run->report ?? [], array_flip(['setup', 'rule_results', 'rule_guide', 'progress']));
        }
        foreach (['report', 'verification', 'error'] as $key) {
            if (array_key_exists($key, $attributes)) {
                $attributes[$key] = $this->redactIdentityData($attributes[$key]);
            }
        }
        DB::transaction(function () use ($run, $attributes) {
            $current = QaRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($current->status === 'cancelled') {
                throw new RuntimeException('The run was stopped.');
            }
            $current->update($attributes);
        });
        $run->refresh();
    }

    private function step(QaRun $run, string $kind, string $summary, array $data = []): void
    {
        $run->steps()->create(['sequence' => $run->steps()->count() + 1, 'kind' => $kind, 'summary' => mb_substr($this->redactIdentityData($summary), 0, 3000), 'data' => $this->redactIdentityData($data)]);
    }

    private function finish(QaRun $run, string $status, array $report): void
    {
        $this->assertActive($run);
        $report = $this->includeModelAttempts($report);
        $persistedFeed = $run->fresh()?->report['progress']['feed'] ?? null;
        $memoryFeed = app(RunActivityFeed::class)->entries();
        $latestFeed = is_array($persistedFeed) && count($persistedFeed) >= count($memoryFeed)
            ? $persistedFeed
            : $memoryFeed;
        if (is_array($latestFeed) && $latestFeed !== []) {
            $report['agent_feed'] = RunActivityFeed::finalizeEntries($latestFeed, $status === 'failed' ? 'error' : 'done');
        }
        if (isset($run->report['rule_results'])) {
            $report['rule_results'] = app(RuleExecution::class)->finalize($run, ($report['checked_pages'] ?? []) !== []);
        }
        if ($run->advanced && isset($run->report['rule_guide'])) {
            $report['rule_guide'] ??= $run->report['rule_guide'];
        }
        $data = isset($report['message']) ? ['message' => $report['message']] : [];
        if (($report['message'] ?? null) === 'http_status') {
            $data['document_status'] = $report['failure']['document_status'];
        }
        DB::transaction(function () use ($run, $status, $report, $data): void {
            $this->updateActive($run, ['status' => $status, 'report' => $report, 'finished_at' => now()]);
            $this->step($run, 'result', $report['summary'] ?? 'Run finished.', $data);
        });
        RunDiagnostics::event($run, 'finished', $status, [
            'candidate_retained' => ! empty($run->patch_files),
            'reason' => $report['repair_outcome']['code'] ?? $report['message'] ?? null,
            'document_status' => $report['failure']['document_status'] ?? null,
            'failed_rule_count' => count(array_filter($report['rule_results'] ?? [], fn (array $rule): bool => $rule['status'] === 'failed')),
            'duration_ms' => $run->started_at ? (int) $run->started_at->diffInMilliseconds(now()) : null,
        ]);
        app(ProjectQaMemory::class)->recordRun($run, $this->qaPassword !== null ? [$this->qaPassword] : []);
    }

    private function includeModelAttempts(array $report): array
    {
        $attempts = Context::getHidden('qa_model_attempts', []);
        if ((! is_array($attempts) || $attempts === []) && is_array($report['progress']['model_attempts'] ?? null)) {
            $attempts = $report['progress']['model_attempts'];
        }
        if (is_array($attempts) && $attempts !== []) {
            $report['guided_trace'] = [...($report['guided_trace'] ?? []), ...$attempts];
        }

        return $report;
    }

    private function assertActive(QaRun $run): void
    {
        if ($run->fresh()->status === 'cancelled') {
            throw new RuntimeException('The run was stopped.');
        }
    }

    private function actionSummary(array $action, ?array $element): string
    {
        $name = $element['label'] ?? $element['text'] ?? $element['tag'] ?? '';

        return ucfirst(str_replace('_', ' ', $action['tool'])).($name ? ' · '.mb_substr($name, 0, 100) : '');
    }

    private function recordProgress(QaRun $run, string $stage, string $activity, int $percent, array $extra = []): void
    {
        $latestReport = $run->fresh()?->report ?? ($run->report ?? []);
        $progress = [
            ...($latestReport['progress'] ?? []),
            'stage' => $stage,
            'activity' => $activity,
            'percent' => max(1, min(99, $percent)),
            'updated_at' => now()->toIso8601String(),
            ...$extra,
        ];
        $this->updateActive($run, ['report' => [...$latestReport, 'progress' => $progress]]);
    }

    /** @return list<array{id: int, title: string, expected: string, observed: string, severity: string, sector: ?string, url: ?string, path: ?string}> */
    private function repairableFindings(QaRun $run): array
    {
        $statusOrder = ['observed' => 0, 'needs_review' => 1, 'recommendation' => 2];
        $severityOrder = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

        return $run->findings()
            ->whereIn('status', ['observed', 'needs_review', 'recommendation'])
            ->orderBy('id')
            ->get(['id', 'title', 'severity', 'status', 'expected', 'actual', 'evidence'])
            ->sortBy(fn ($finding): array => [
                $statusOrder[$finding->status] ?? 9,
                ($finding->evidence['category'] ?? null) === 'dependency' ? 1 : 0,
                $severityOrder[$finding->severity] ?? 9,
                $finding->id,
            ])
            ->map(fn ($finding): array => [
                'id' => $finding->id,
                'title' => $finding->title,
                'expected' => $finding->expected,
                'observed' => $finding->actual,
                'severity' => $finding->severity,
                'sector' => is_string($finding->evidence['sector'] ?? null) ? $finding->evidence['sector'] : null,
                'url' => is_string($finding->evidence['url'] ?? null) ? $finding->evidence['url'] : null,
                'path' => is_string($finding->evidence['path'] ?? null) ? $finding->evidence['path'] : null,
            ])
            ->values()
            ->all();
    }
}
