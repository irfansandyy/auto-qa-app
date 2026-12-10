<?php

namespace App\Services;

use App\Models\Finding;
use App\Models\Project;
use App\Models\ProjectQaMemoryEntry;
use App\Models\QaRun;
use App\Services\GitHub\RepositoryUrl;
use BadMethodCallException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ProjectQaMemory
{
    public const LOGIN_EXEMPTION_NOTICE = 'Authentication / test-account sign-in is always required for every fresh browser session and is never skipped by QA memory.';

    private const LOGIN_TITLE_PATTERN = '/^(?:sign[ -]?in|log[ -]?in|masuk|authenticate)\b/i';

    public function __construct(private TargetPolicy $targets) {}

    /** @return array<string, true> */
    public function regressionPages(QaRun $run): array
    {
        if (! $run->automatic || filled($run->guidance)) {
            return [];
        }

        $origin = $this->targets->origin($run->project->website_url);
        $regressions = [];
        $resolved = [];
        foreach ($this->previousRuns($run) as $previous) {
            $failure = $this->documentFailure($previous->report['failure'] ?? null, $origin);
            if ($failure !== null && ! isset($resolved[$failure['url']])) {
                $regressions[$failure['url']] = true;
            }

            $checkedPages = $previous->report['checked_pages'] ?? [];
            foreach (is_array($checkedPages) ? array_slice($checkedPages, 0, 8) : [] as $page) {
                if ($this->sameOriginPage($page, $origin) !== null) {
                    $resolved[$page] = true;
                }
            }
        }

        return $regressions;
    }

    /**
     * @param  list<string>  $currentPaths  Candidate source paths from the currently authorized repository and commit.
     * @return array{prior_observations: int, prior_response_codes: list<int>, related_source_files: list<string>}|array{}
     */
    public function diagnosisContext(QaRun $run, array $currentPaths): array
    {
        if (! $run->automatic || filled($run->guidance) || blank($run->project->repository_url)) {
            return [];
        }

        $origin = $this->targets->origin($run->project->website_url);
        $failure = $this->documentFailure($run->report['failure'] ?? null, $origin);
        if ($failure === null) {
            return [];
        }

        $repository = strtolower(RepositoryUrl::normalize($run->project->repository_url));
        $statuses = [];
        $sourcePaths = [];
        foreach ($this->previousRuns($run) as $previous) {
            $previousFailure = $this->documentFailure($previous->report['failure'] ?? null, $origin);
            if (($previousFailure['url'] ?? null) !== $failure['url']) {
                continue;
            }
            $statuses[] = $previousFailure['status'];
            if ($sourcePaths === [] && $this->matchesRepository($repository, $previous->report['patch_repository'] ?? null)) {
                $patch = $previous->steps()->reorder('sequence', 'desc')->where('kind', 'diagnosis')
                    ->whereNotNull('data->files')->value('data');
                $paths = $patch['files'] ?? [];
                if (is_array($paths)) {
                    $safePaths = array_filter($paths, static fn (mixed $path): bool => is_string($path)
                        && preg_match('~\A(?:app|resources/views|routes)/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)+\z~D', $path) === 1);
                    $sourcePaths = array_slice(array_values(array_intersect($safePaths, $currentPaths)), 0, 4);
                }
            }
        }

        return $statuses === [] ? [] : ['prior_observations' => count($statuses),
            'prior_response_codes' => array_values(array_unique($statuses)), 'related_source_files' => $sourcePaths];
    }

    /** @return list<array{title: string, state: string, sector: string}> */
    public function guidedContext(QaRun $run): array
    {
        $scenarios = [];
        foreach ($this->previousRuns($run) as $previous) {
            foreach (array_slice($previous->report['guided_scenarios'] ?? [], 0, 12) as $scenario) {
                $title = $scenario['title'] ?? null;
                $state = $scenario['status'] ?? null;
                $sector = $scenario['sector'] ?? null;
                if (! is_string($title) || $title === 'Sign in with the test account'
                    || ! in_array($state, ['passed', 'failed', 'not_tested'], true)
                    || ! in_array($sector, GuidedRunInput::BROWSER_SECTORS, true)) {
                    continue;
                }
                $title = mb_substr(GuidedRunInput::guidance($title), 0, 140);
                $scenarios[mb_strtolower($title)] ??= ['title' => $title, 'state' => $state, 'sector' => $sector];
            }
        }

        return array_slice(array_values($scenarios), 0, 8);
    }

    /** @return array<string, true> */
    public function surfacePages(QaRun $run): array
    {
        $origin = $this->targets->origin($run->project->website_url);
        $pages = [];
        foreach ($this->previousRuns($run) as $previous) {
            foreach (array_slice((array) ($previous->report['guided_budget']['surface_pages'] ?? []), 0, 18) as $page) {
                if ($this->sameOriginPage($page, $origin) !== null) {
                    $pages[$page] = true;
                }
            }
        }

        return $pages;
    }

    /**
     * Persist structured, commit-aware QA memory entries for a completed run.
     *
     * @param  list<string>  $secrets
     */
    public function recordRun(QaRun $run, array $secrets = []): void
    {
        if ($run->status === 'cancelled') {
            return;
        }

        $project = $run->project;
        if (! $project instanceof Project) {
            return;
        }

        $origin = $this->safeOrigin($project->website_url);
        $commitSha = $this->resolveCommitSha($run);
        $allSecrets = $this->collectSecrets($run, $secrets);
        $report = is_array($run->report) ? $run->report : [];
        $findings = $run->findings()->get();

        $unhealthyUrls = $this->collectUnhealthyUrls($findings, $report, $origin);
        $this->recordHealthyPages($project, $run, $report, $origin, $commitSha, $allSecrets, $unhealthyUrls);
        $this->recordGuidedScenarios($project, $run, $report, $origin, $commitSha, $allSecrets);
        $this->recordFindings($project, $run, $findings, $report, $origin, $commitSha, $allSecrets);
    }

    /**
     * Build commit-aware QA memory context for browser review, repair, and automatic navigation.
     *
     * @return array{
     *     current_commit_sha: ?string,
     *     commit_changed: bool,
     *     prior_commit_shas: list<string>,
     *     already_passed_this_commit: list<array{kind: string, title: string, url: ?string, sector: ?string}>,
     *     already_diagnosed_this_commit: list<array{kind: string, title: string, url: ?string, sector: ?string, finding_signature: ?string, diagnosis_summary: ?string, repair_status: ?string}>,
     *     already_fixed_this_commit: list<array{kind: string, title: string, url: ?string, sector: ?string, finding_signature: ?string, diagnosis_summary: ?string, repair_status: ?string, pr_url: ?string}>,
     *     yet_to_be_tested: list<array{kind: string, title: string, url: ?string, sector: ?string, prior_outcome: string}>,
     *     needs_recheck_for_new_commit: list<array{kind: string, prior_commit_sha: ?string, prior_outcome: string, title: string, url: ?string, sector: ?string, finding_signature: ?string, diagnosis_summary: ?string, repair_status: ?string, pr_url: ?string}>,
     *     login_exemption: string,
     * }
     */
    public function commitAwareContext(QaRun $run, ?string $currentSha = null): array
    {
        $project = $run->project;
        $normalizedCurrentSha = $this->resolveCommitSha($run, $currentSha);
        if (! $project instanceof Project) {
            return $this->emptyCommitAwareContext($normalizedCurrentSha);
        }

        $origin = $this->safeOrigin($project->website_url);
        $allSecrets = $this->collectSecrets($run);
        $entries = $project->qaMemories()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(120)
            ->get();

        $alreadyPassed = [];
        $alreadyDiagnosed = [];
        $alreadyFixed = [];
        $yetToBeTested = [];
        $needsRecheck = [];
        $priorCommitShas = [];
        $commitChanged = false;
        $knownUrls = [];
        $sameCommitDefectTitles = [];
        $priorDefectTitles = [];
        $deferredSameCommitFailedFlows = [];
        $deferredPriorFailedFlows = [];

        foreach ($entries as $entry) {
            $title = Str::squish($this->redactText((string) $entry->title, $allSecrets));
            if ($title === '' || $this->isLoginTitle($title)) {
                continue;
            }

            $url = null;
            if ($entry->url !== null && $entry->url !== '') {
                $url = $origin !== null ? $this->sameOriginPage($entry->url, $origin) : null;
                if ($url === null) {
                    continue;
                }
            }

            $entrySha = $this->normalizeSha($entry->commit_sha);
            $diagnosisSummary = $this->scrubSummary($entry->diagnosis_summary, $allSecrets, 400);
            $sameCommit = $entrySha === $normalizedCurrentSha;

            if ($sameCommit) {
                if ($entry->outcome === 'passed') {
                    $alreadyPassed[] = [
                        'kind' => $entry->kind,
                        'title' => $title,
                        'url' => $url,
                        'sector' => $entry->sector,
                    ];
                    if ($url !== null) {
                        $knownUrls[$url] = true;
                    }
                } elseif ($entry->outcome === 'diagnosed') {
                    $alreadyDiagnosed[] = [
                        'kind' => $entry->kind,
                        'title' => $title,
                        'url' => $url,
                        'sector' => $entry->sector,
                        'finding_signature' => $entry->finding_signature,
                        'diagnosis_summary' => $diagnosisSummary,
                        'repair_status' => $entry->repair_status,
                    ];
                    if ($entry->kind === 'defect') {
                        $sameCommitDefectTitles[mb_strtolower($title)] = true;
                    }
                    if ($url !== null) {
                        $knownUrls[$url] = true;
                    }
                } elseif ($entry->outcome === 'fixed') {
                    $alreadyFixed[] = [
                        'kind' => $entry->kind,
                        'title' => $title,
                        'url' => $url,
                        'sector' => $entry->sector,
                        'finding_signature' => $entry->finding_signature,
                        'diagnosis_summary' => $diagnosisSummary,
                        'repair_status' => $entry->repair_status,
                        'pr_url' => $entry->pr_url,
                    ];
                    if ($entry->kind === 'defect') {
                        $sameCommitDefectTitles[mb_strtolower($title)] = true;
                    }
                    if ($url !== null) {
                        $knownUrls[$url] = true;
                    }
                } elseif (in_array($entry->outcome, ['not_tested', 'failed'], true)) {
                    $item = [
                        'kind' => $entry->kind,
                        'title' => $title,
                        'url' => $url,
                        'sector' => $entry->sector,
                        'prior_outcome' => $entry->outcome,
                    ];
                    if ($entry->kind === 'flow' && $entry->outcome === 'failed') {
                        $deferredSameCommitFailedFlows[] = $item;
                    } else {
                        $yetToBeTested[] = $item;
                        if ($url !== null) {
                            $knownUrls[$url] = true;
                        }
                    }
                }

                continue;
            }

            $commitChanged = true;
            if ($entrySha !== null) {
                $priorCommitShas[$entrySha] = true;
            }

            if ($entry->outcome === 'not_tested') {
                $yetToBeTested[] = [
                    'kind' => $entry->kind,
                    'title' => $title,
                    'url' => $url,
                    'sector' => $entry->sector,
                    'prior_outcome' => 'not_tested',
                ];
                if ($url !== null) {
                    $knownUrls[$url] = true;
                }

                continue;
            }

            if (in_array($entry->outcome, ['passed', 'diagnosed', 'fixed', 'failed'], true)) {
                $recheckItem = [
                    'kind' => $entry->kind,
                    'prior_commit_sha' => $entrySha,
                    'prior_outcome' => $entry->outcome,
                    'title' => $title,
                    'url' => $url,
                    'sector' => $entry->sector,
                    'finding_signature' => $entry->finding_signature,
                    'diagnosis_summary' => $diagnosisSummary,
                    'repair_status' => $entry->repair_status,
                    'pr_url' => $entry->pr_url,
                ];
                if ($entry->kind === 'defect') {
                    $priorDefectTitles[mb_strtolower($title)] = true;
                }
                if ($entry->kind === 'flow' && $entry->outcome === 'failed') {
                    $deferredPriorFailedFlows[] = $recheckItem;
                } else {
                    $needsRecheck[] = $recheckItem;
                    if ($url !== null) {
                        $knownUrls[$url] = true;
                    }
                }
            }
        }

        foreach ($deferredSameCommitFailedFlows as $flowItem) {
            if (! isset($sameCommitDefectTitles[mb_strtolower($flowItem['title'])])) {
                $yetToBeTested[] = $flowItem;
                if ($flowItem['url'] !== null) {
                    $knownUrls[$flowItem['url']] = true;
                }
            }
        }

        foreach ($deferredPriorFailedFlows as $flowItem) {
            if (! isset($priorDefectTitles[mb_strtolower($flowItem['title'])])) {
                $needsRecheck[] = $flowItem;
                if ($flowItem['url'] !== null) {
                    $knownUrls[$flowItem['url']] = true;
                }
            }
        }

        foreach ($this->discoveredSurfacePages($run, $origin) as $page) {
            if (! isset($knownUrls[$page])) {
                $yetToBeTested[] = [
                    'kind' => 'page',
                    'title' => mb_substr($this->redactText($page, $allSecrets), 0, 200),
                    'url' => $page,
                    'sector' => null,
                    'prior_outcome' => 'not_tested',
                ];
                $knownUrls[$page] = true;
            }
        }

        return [
            'current_commit_sha' => $normalizedCurrentSha,
            'commit_changed' => $commitChanged,
            'prior_commit_shas' => array_keys($priorCommitShas),
            'already_passed_this_commit' => array_slice($alreadyPassed, 0, 30),
            'already_diagnosed_this_commit' => array_slice($alreadyDiagnosed, 0, 30),
            'already_fixed_this_commit' => array_slice($alreadyFixed, 0, 30),
            'yet_to_be_tested' => array_slice($yetToBeTested, 0, 30),
            'needs_recheck_for_new_commit' => array_slice($needsRecheck, 0, 30),
            'login_exemption' => self::LOGIN_EXEMPTION_NOTICE,
        ];
    }

    public function findingSignatureForRun(Finding $finding, QaRun $run): string
    {
        $origin = $this->safeOrigin($run->project?->website_url);
        $secrets = $this->collectSecrets($run);

        return $this->computeFindingSignature($finding, $origin, $secrets);
    }

    public function sameOriginUrlForProject(mixed $url, ?Project $project): ?string
    {
        $origin = $this->safeOrigin($project?->website_url);
        if ($origin === null) {
            return null;
        }

        return $this->sameOriginPage($url, $origin);
    }

    public function isLoginTitle(string $title): bool
    {
        $trimmed = trim($title);
        if ($trimmed === '' || strcasecmp($trimmed, 'Sign in with the test account') === 0) {
            return true;
        }

        return preg_match(self::LOGIN_TITLE_PATTERN, $trimmed) === 1;
    }

    /** @return array<string, mixed> */
    private function emptyCommitAwareContext(?string $currentSha): array
    {
        return [
            'current_commit_sha' => $currentSha,
            'commit_changed' => false,
            'prior_commit_shas' => [],
            'already_passed_this_commit' => [],
            'already_diagnosed_this_commit' => [],
            'already_fixed_this_commit' => [],
            'yet_to_be_tested' => [],
            'needs_recheck_for_new_commit' => [],
            'login_exemption' => self::LOGIN_EXEMPTION_NOTICE,
        ];
    }

    /**
     * @param  Collection<int, Finding>  $findings
     * @param  array<string, mixed>  $report
     * @return array<string, true>
     */
    private function collectUnhealthyUrls(Collection $findings, array $report, ?string $origin): array
    {
        if ($origin === null) {
            return [];
        }

        $unhealthy = [];
        foreach ($findings as $finding) {
            $evidence = is_array($finding->evidence) ? $finding->evidence : [];
            $url = $this->sameOriginPage($evidence['url'] ?? null, $origin);
            if ($url !== null) {
                $unhealthy[$url] = true;
            }
        }

        $failureUrl = $this->sameOriginPage($report['failure']['url'] ?? null, $origin);
        if ($failureUrl !== null) {
            $unhealthy[$failureUrl] = true;
        }

        foreach (is_array($report['guided_scenarios'] ?? null) ? $report['guided_scenarios'] : [] as $scenario) {
            if (is_array($scenario) && ($scenario['status'] ?? null) === 'failed') {
                $scenarioUrl = $this->sameOriginPage($scenario['url'] ?? null, $origin);
                if ($scenarioUrl !== null) {
                    $unhealthy[$scenarioUrl] = true;
                }
            }
        }

        return $unhealthy;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>  $secrets
     * @param  array<string, true>  $unhealthyUrls
     */
    private function recordHealthyPages(
        Project $project,
        QaRun $run,
        array $report,
        ?string $origin,
        ?string $commitSha,
        array $secrets,
        array $unhealthyUrls,
    ): void {
        if ($origin === null) {
            return;
        }

        $candidates = array_merge(
            is_array($report['checked_pages'] ?? null) ? $report['checked_pages'] : [],
            is_array($report['guided_budget']['surface_pages'] ?? null) ? $report['guided_budget']['surface_pages'] : [],
        );

        $seen = [];
        foreach ($candidates as $page) {
            $url = $this->sameOriginPage($page, $origin);
            if ($url === null || isset($seen[$url]) || isset($unhealthyUrls[$url])) {
                continue;
            }
            $seen[$url] = true;

            $title = mb_substr($this->redactText($url, $secrets), 0, 200);
            if ($title === '' || $this->isLoginTitle($title)) {
                continue;
            }

            ProjectQaMemoryEntry::query()->updateOrCreate(
                ['project_id' => $project->id, 'scope_key' => 'page:'.sha1($url)],
                [
                    'qa_run_id' => $run->id,
                    'commit_sha' => $commitSha,
                    'kind' => 'page',
                    'title' => $title,
                    'url' => $url,
                    'sector' => null,
                    'finding_signature' => null,
                    'outcome' => 'passed',
                    'diagnosis_summary' => null,
                    'repair_status' => null,
                    'pr_url' => null,
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>  $secrets
     */
    private function recordGuidedScenarios(
        Project $project,
        QaRun $run,
        array $report,
        ?string $origin,
        ?string $commitSha,
        array $secrets,
    ): void {
        $scenarios = $report['guided_scenarios'] ?? null;
        if (! is_array($scenarios)) {
            return;
        }

        foreach ($scenarios as $scenario) {
            if (! is_array($scenario)) {
                continue;
            }
            $rawTitle = $scenario['title'] ?? null;
            $status = $scenario['status'] ?? null;
            if (! is_string($rawTitle) || ! in_array($status, ['passed', 'not_tested', 'failed'], true)) {
                continue;
            }
            if ($this->isLoginTitle($rawTitle)) {
                continue;
            }
            $cleanTitle = Str::squish($this->redactText(GuidedRunInput::guidance($rawTitle), $secrets));
            if ($cleanTitle === '' || $this->isLoginTitle($cleanTitle)) {
                continue;
            }

            $url = $origin !== null ? $this->sameOriginPage($scenario['url'] ?? null, $origin) : null;
            $rawSector = $scenario['sector'] ?? null;
            $sector = is_string($rawSector) && in_array($rawSector, QaSectors::ALL, true)
                ? mb_substr($rawSector, 0, 40)
                : null;
            $rawSummary = is_string($scenario['root_cause_analysis'] ?? null)
                ? $scenario['root_cause_analysis']
                : (is_string($scenario['observed'] ?? null) ? $scenario['observed'] : null);
            $summary = $status === 'passed' ? null : $this->scrubSummary($rawSummary, $secrets, 400);

            ProjectQaMemoryEntry::query()->updateOrCreate(
                ['project_id' => $project->id, 'scope_key' => 'flow:'.sha1(mb_strtolower($cleanTitle))],
                [
                    'qa_run_id' => $run->id,
                    'commit_sha' => $commitSha,
                    'kind' => 'flow',
                    'title' => mb_substr($cleanTitle, 0, 200),
                    'url' => $url,
                    'sector' => $sector,
                    'finding_signature' => null,
                    'outcome' => $status,
                    'diagnosis_summary' => $summary,
                    'repair_status' => null,
                    'pr_url' => null,
                ],
            );
        }
    }

    /**
     * @param  Collection<int, Finding>  $findings
     * @param  array<string, mixed>  $report
     * @param  list<string>  $secrets
     */
    private function recordFindings(
        Project $project,
        QaRun $run,
        Collection $findings,
        array $report,
        ?string $origin,
        ?string $commitSha,
        array $secrets,
    ): void {
        if ($findings->isEmpty()) {
            return;
        }

        $verifiedIds = array_map('intval', array_filter((array) ($report['verified_findings'] ?? []), 'is_numeric'));
        $targetedIds = array_map('intval', array_filter([
            ...((array) ($report['proposal_targets'] ?? [])),
            ...((array) ($report['attempted_findings'] ?? [])),
        ], 'is_numeric'));
        $prUrl = is_string($run->pr_url) && trim($run->pr_url) !== ''
            ? mb_substr($this->redactText(trim($run->pr_url), $secrets), 0, 500)
            : null;
        $nonDependencyCount = $findings->filter(
            static fn (Finding $item): bool => ($item->evidence['category'] ?? null) !== 'dependency',
        )->count();

        $recordedOutcomes = [];
        foreach ($findings as $finding) {
            $evidence = is_array($finding->evidence) ? $finding->evidence : [];
            $cleanTitle = Str::squish($this->redactText(GuidedRunInput::guidance((string) $finding->title), $secrets));
            if ($cleanTitle === '') {
                $cleanTitle = 'Finding #'.$finding->id;
            }

            $url = $origin !== null ? $this->sameOriginPage($evidence['url'] ?? null, $origin) : null;
            $rawSector = $evidence['sector'] ?? null;
            $sector = is_string($rawSector) && trim($rawSector) !== ''
                ? mb_substr(trim($rawSector), 0, 40)
                : null;
            $signature = $this->computeFindingSignature($finding, $origin, $secrets);
            $scopeKey = 'defect:'.$signature;

            $isVerified = in_array((int) $finding->id, $verifiedIds, true);
            $isTargeted = $this->isFindingTargeted($finding, $report, $targetedIds, $nonDependencyCount, $origin);
            $isFixed = $isVerified || ($prUrl !== null && $isTargeted);

            if (($recordedOutcomes[$scopeKey] ?? null) === 'fixed' && ! $isFixed) {
                continue;
            }

            $outcome = $isFixed ? 'fixed' : 'diagnosed';
            $recordedOutcomes[$scopeKey] = $outcome;
            $repairStatus = $isFixed
                ? ($prUrl !== null ? 'pr_opened' : 'verified')
                : (! empty($run->patch_files) ? 'proposed' : 'none');

            $rawSummary = match (true) {
                is_string($evidence['root_cause_analysis'] ?? null) && trim($evidence['root_cause_analysis']) !== '' => $evidence['root_cause_analysis'],
                is_string($report['diagnosis'] ?? null) && trim($report['diagnosis']) !== '' => $report['diagnosis'],
                is_string($finding->actual) && trim($finding->actual) !== '' => $finding->actual,
                is_string($evidence['remediation'] ?? null) && trim($evidence['remediation']) !== '' => $evidence['remediation'],
                default => null,
            };

            ProjectQaMemoryEntry::query()->updateOrCreate(
                ['project_id' => $project->id, 'scope_key' => $scopeKey],
                [
                    'qa_run_id' => $run->id,
                    'commit_sha' => $commitSha,
                    'kind' => 'defect',
                    'title' => mb_substr($cleanTitle, 0, 200),
                    'url' => $url,
                    'sector' => $sector,
                    'finding_signature' => $signature,
                    'outcome' => $outcome,
                    'diagnosis_summary' => $this->scrubSummary($rawSummary, $secrets, 400),
                    'repair_status' => $repairStatus,
                    'pr_url' => $isFixed ? $prUrl : null,
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<int>  $targetedIds
     */
    private function isFindingTargeted(
        Finding $finding,
        array $report,
        array $targetedIds,
        int $nonDependencyCount,
        ?string $origin,
    ): bool {
        if ($targetedIds !== []) {
            return in_array((int) $finding->id, $targetedIds, true);
        }

        $evidence = is_array($finding->evidence) ? $finding->evidence : [];
        $failure = is_array($report['failure'] ?? null) ? $report['failure'] : [];
        if ($failure !== []) {
            $findingUrl = $origin !== null ? $this->sameOriginPage($evidence['url'] ?? null, $origin) : null;
            $failureUrl = $origin !== null ? $this->sameOriginPage($failure['url'] ?? null, $origin) : null;
            if ($findingUrl !== null && $failureUrl !== null && $findingUrl === $failureUrl) {
                return true;
            }
            if (is_string($failure['title'] ?? null) && Str::squish(mb_strtolower($failure['title'])) === Str::squish(mb_strtolower((string) $finding->title))) {
                return true;
            }
        }

        return $nonDependencyCount === 1 && ($evidence['category'] ?? null) !== 'dependency';
    }

    /** @param  list<string>  $secrets */
    private function computeFindingSignature(Finding $finding, ?string $origin, array $secrets): string
    {
        $evidence = is_array($finding->evidence) ? $finding->evidence : [];
        $rule = strtolower(trim((string) ($evidence['rule'] ?? ($evidence['code'] ?? ($evidence['category'] ?? '')))));
        $category = strtolower(trim((string) ($evidence['category'] ?? '')));
        $sector = strtolower(trim((string) ($evidence['sector'] ?? '')));

        $normalizedUrl = $origin !== null ? $this->sameOriginPage($evidence['url'] ?? null, $origin) : null;
        $urlPart = $normalizedUrl !== null ? (parse_url($normalizedUrl, PHP_URL_PATH) ?: '/') : '';
        $pathPart = is_string($evidence['path'] ?? null)
            ? strtolower(trim($this->redactText($evidence['path'], $secrets)))
            : '';
        $location = match (true) {
            $pathPart !== '' && $urlPart !== '' => $pathPart.'|'.$urlPart,
            $pathPart !== '' => $pathPart,
            default => $urlPart,
        };

        $titlePart = Str::squish(mb_strtolower($this->redactText(GuidedRunInput::guidance((string) $finding->title), $secrets)));

        return 'sig:'.hash('sha256', implode('|', [$rule, $category, $sector, $location, $titlePart]));
    }

    /** @return list<string> */
    private function discoveredSurfacePages(QaRun $run, ?string $origin): array
    {
        if ($origin === null || ! $run->project instanceof Project) {
            return [];
        }

        $pages = [];
        foreach (array_keys($this->surfacePages($run)) as $page) {
            $normalized = $this->sameOriginPage($page, $origin);
            if ($normalized !== null) {
                $pages[$normalized] = true;
            }
        }

        $query = $run->project->runs()->reorder('id', 'desc')
            ->whereNotNull('finished_at')
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('review_depth');
        if ($run->id !== null) {
            $query->where('id', '<', $run->id);
        }

        foreach ($query->limit(12)->get(['id', 'report']) as $previous) {
            foreach (array_slice((array) ($previous->report['guided_budget']['surface_pages'] ?? []), 0, 18) as $page) {
                $normalized = $this->sameOriginPage($page, $origin);
                if ($normalized !== null) {
                    $pages[$normalized] = true;
                }
            }
        }

        return array_keys($pages);
    }

    private function resolveCommitSha(QaRun $run, ?string $overrideSha = null): ?string
    {
        $candidates = [
            $overrideSha,
            $run->base_sha,
            is_array($run->report ?? null) ? ($run->report['source_reference']['sha'] ?? null) : null,
            $run->project?->deployed_sha,
        ];

        foreach ($candidates as $candidate) {
            $normalized = $this->normalizeSha($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private function normalizeSha(mixed $sha): ?string
    {
        if (! is_string($sha)) {
            return null;
        }
        $normalized = strtolower(trim($sha));

        return preg_match('/\A[0-9a-f]{40,64}\z/', $normalized) === 1 ? $normalized : null;
    }

    private function safeOrigin(?string $websiteUrl): ?string
    {
        if (! is_string($websiteUrl) || trim($websiteUrl) === '') {
            return null;
        }

        try {
            return $this->targets->origin($websiteUrl);
        } catch (InvalidArgumentException) {
            return null;
        } catch (BadMethodCallException) {
            return $this->parseOrigin($websiteUrl);
        }
    }

    /**
     * @param  list<string>  $secrets
     * @return list<string>
     */
    private function collectSecrets(QaRun $run, array $secrets = []): array
    {
        $runCredentials = is_array($run->target_credentials) ? $run->target_credentials : [];
        $projectCredentials = is_array($run->project?->website_test_account) ? $run->project->website_test_account : [];
        $hiddenSecrets = Context::getHidden('qa_redacted_secrets', []);

        return array_values(array_unique(array_filter([
            ...$secrets,
            ...GuidedRunInput::secrets($runCredentials),
            ...GuidedRunInput::secrets($projectCredentials),
            ...(is_array($hiddenSecrets) ? $hiddenSecrets : []),
        ], static fn (mixed $secret): bool => is_string($secret) && $secret !== '')));
    }

    /** @param  list<string>  $secrets */
    private function redactText(string $value, array $secrets): string
    {
        if ($secrets === []) {
            return $value;
        }

        return GuidedRunInput::redact($value, $secrets);
    }

    /** @param  list<string>  $secrets */
    private function scrubSummary(?string $text, array $secrets, int $maxLength = 400): ?string
    {
        if (! is_string($text)) {
            return null;
        }

        $squished = Str::squish($this->redactText(GuidedRunInput::guidance($text), $secrets));
        if ($squished === '') {
            return null;
        }
        if (mb_strlen($squished) <= $maxLength) {
            return $squished;
        }

        return rtrim(mb_substr($squished, 0, $maxLength - 3)).'...';
    }

    /** @return Collection<int, QaRun> */
    private function previousRuns(QaRun $run): Collection
    {
        return $run->project->runs()->reorder('id', 'desc')->where('id', '<', $run->id)
            ->where('automatic', true)->whereNotNull('finished_at')->where('status', '!=', 'cancelled')
            ->limit(12)->get(['id', 'report']);
    }

    /** @return array{url: string, status: int}|null */
    private function documentFailure(mixed $evidence, string $origin): ?array
    {
        if (! is_array($evidence) || ($evidence['method'] ?? null) !== 'GET' || ! is_int($evidence['document_status'] ?? null)) {
            return null;
        }
        $status = $evidence['document_status'];
        if (! in_array($status, [404, 410], true) && ($status < 500 || $status > 599 || in_array($status, [502, 503, 504], true))) {
            return null;
        }
        $url = $this->sameOriginPage($evidence['url'] ?? null, $origin);

        return $url === null ? null : ['url' => $url, 'status' => $status];
    }

    private function sameOriginPage(mixed $url, string $origin): ?string
    {
        if (! is_string($url) || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        try {
            $parsedOrigin = $this->targets->origin($url);
        } catch (InvalidArgumentException) {
            return null;
        } catch (BadMethodCallException) {
            $parsedOrigin = $this->parseOrigin($url);
            if ($parsedOrigin === null) {
                return null;
            }
        }

        return $parsedOrigin === $origin ? $parsedOrigin.($parts['path'] ?? '') : null;
    }

    private function parseOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower($parts['host']).(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80) ? '' : ':'.$port);
    }

    private function matchesRepository(string $repository, mixed $candidate): bool
    {
        if (! is_string($candidate)) {
            return false;
        }

        try {
            return $repository === strtolower(RepositoryUrl::normalize($candidate));
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
