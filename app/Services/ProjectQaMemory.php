<?php

namespace App\Services;

use App\Models\QaRun;
use App\Services\GitHub\RepositoryUrl;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

class ProjectQaMemory
{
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
        if (! is_array($parts) || empty($parts['host']) || ! in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $this->targets->origin($url) === $origin ? $url : null;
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
