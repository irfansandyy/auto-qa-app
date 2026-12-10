<?php

namespace App\Services;

use App\Models\QaRun;

/**
 * Computes a dynamic, human-readable duration estimate for the live run progress UI.
 *
 * IMPORTANT: This estimate is strictly for UI display. It must NEVER be passed
 * to any LLM prompt, model context, execution deadline, or timeout.
 */
class RunTimeEstimator
{
    /**
     * @param  array{
     *     current_stage: string,
     *     percent: int,
     *     pages_audited: int,
     *     files_audited: int,
     *     findings_count: int,
     *     feed: list<array<string, mixed>>,
     * }  $progress
     * @return array{
     *     min_seconds: int,
     *     max_seconds: int,
     *     remaining_min_seconds: int,
     *     remaining_max_seconds: int,
     *     label: string,
     *     basis: string,
     *     deep_analysis: bool,
     * }
     */
    public function estimate(QaRun $run, array $progress): array
    {
        $sectors = $run->qaSectors();
        $sectorCount = max(1, count($sectors));
        $isFix = $run->run_mode === QaRun::CHECK_AND_FIX;
        $isExtended = $run->review_depth === 'extended';
        $hasRepo = filled($run->project?->repository_url);

        $pages = max(1, (int) ($progress['pages_audited'] ?? 0));
        $files = max(0, (int) ($progress['files_audited'] ?? 0));
        $findings = max(0, (int) ($progress['findings_count'] ?? 0));
        $feed = is_array($progress['feed'] ?? null) ? $progress['feed'] : [];
        $stage = (string) ($progress['current_stage'] ?? 'queued');
        $percent = max(0, min(100, (int) ($progress['percent'] ?? 0)));

        // Base parametric total estimate (seconds) driven by real scope factors.
        $baseMin = 45 + ($sectorCount * 12);
        $baseMax = 90 + ($sectorCount * 22);

        if ($hasRepo) {
            $baseMin += 25 + min(120, $files * 2);
            $baseMax += 50 + min(220, $files * 4);
        }
        if ($isExtended) {
            $baseMin = (int) round($baseMin * 1.65);
            $baseMax = (int) round($baseMax * 1.85);
        }
        if ($isFix) {
            $findingWeight = min(45, max(1, $findings));
            $baseMin += 90 + ($findingWeight * 8);
            $baseMax += 210 + ($findingWeight * 16);
        }
        if ($pages > 2) {
            $baseMin += min(180, ($pages - 2) * 12);
            $baseMax += min(300, ($pages - 2) * 20);
        }

        // Adjust for observed active model tier & actual turn durations in this run.
        [$activeModel, $avgThinkSeconds] = $this->observedModelSpeed($feed);
        $modelMultiplier = $this->modelTierMultiplier($activeModel, $avgThinkSeconds);
        $baseMin = (int) round($baseMin * $modelMultiplier);
        $baseMax = (int) round($baseMax * $modelMultiplier);

        // Blend with project historical median duration (same mode) when available.
        $historicalMedian = $this->historicalMedianSeconds($run);
        if ($historicalMedian !== null) {
            $histMin = (int) round($historicalMedian * 0.8);
            $histMax = (int) round($historicalMedian * 1.35);
            $baseMin = (int) round(($baseMin * 0.45) + ($histMin * 0.55));
            $baseMax = (int) round(($baseMax * 0.45) + ($histMax * 0.55));
        }

        $minTotal = max(30, $baseMin);
        $maxTotal = max($minTotal + 45, $baseMax);

        $started = $run->started_at ?? $run->created_at;
        $elapsed = $started !== null ? max(0, (int) $started->diffInSeconds(now())) : 0;

        $deepAnalysis = false;
        if ($stage === 'queued' || $elapsed < 10) {
            $remMin = $minTotal;
            $remMax = $maxTotal;
        } else {
            // Smoothly combine stage progress and elapsed time without ever rushing or showing negative values.
            $stageFractionRemaining = max(0.08, (100 - $percent) / 100.0);
            $byElapsedMin = $minTotal - $elapsed;
            $byElapsedMax = $maxTotal - $elapsed;
            if ($byElapsedMax <= 15) {
                $deepAnalysis = true;
                $remMin = max(30, (int) round($minTotal * $stageFractionRemaining * 0.5));
                $remMax = max($remMin + 60, (int) round($maxTotal * $stageFractionRemaining * 0.8));
            } else {
                $remMin = max(20, (int) round(($byElapsedMin > 0 ? $byElapsedMin : ($minTotal * $stageFractionRemaining * 0.5))));
                $remMax = max($remMin + 30, (int) round($byElapsedMax));
            }
        }

        $label = $deepAnalysis
            ? __('ui.run_progress.dynamic_estimate.deep_analysis')
            : $this->formatRange($remMin, $remMax, $stage === 'queued' || $elapsed < 10);

        $basisParts = [
            trans_choice('ui.run_progress.dynamic_estimate.basis_sectors', $sectorCount, ['count' => $sectorCount]),
        ];
        if ($findings > 0) {
            $basisParts[] = trans_choice('ui.run_progress.findings', $findings, ['count' => $findings]);
        }
        if ($activeModel !== null) {
            $basisParts[] = $activeModel;
        }
        if ($historicalMedian !== null) {
            $basisParts[] = __('ui.run_progress.dynamic_estimate.basis_history');
        }

        return [
            'min_seconds' => $minTotal,
            'max_seconds' => $maxTotal,
            'remaining_min_seconds' => $remMin,
            'remaining_max_seconds' => $remMax,
            'label' => $label,
            'basis' => implode(' · ', $basisParts),
            'deep_analysis' => $deepAnalysis,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $feed
     * @return array{0: ?string, 1: ?float}
     */
    private function observedModelSpeed(array $feed): array
    {
        $activeModel = null;
        $durations = [];
        foreach ($feed as $entry) {
            if (($entry['kind'] ?? null) !== 'thinking') {
                continue;
            }
            if (is_string($entry['model'] ?? null) && trim($entry['model']) !== '') {
                $activeModel = trim($entry['model']);
            }
            if (is_int($entry['duration_ms'] ?? null) && $entry['duration_ms'] > 0) {
                $durations[] = $entry['duration_ms'] / 1000.0;
            }
        }

        $avg = $durations !== [] ? array_sum($durations) / count($durations) : null;

        return [$activeModel, $avg];
    }

    private function modelTierMultiplier(?string $model, ?float $avgThinkSeconds): float
    {
        $tier = match (true) {
            $model !== null && preg_match('/\Agemini-4-(?:hydrogen|neon)/', $model) === 1 => 1.45,
            $model !== null && str_starts_with($model, 'gemma-4-') => 1.15,
            $model !== null && str_contains($model, 'flash-lite') => 0.85,
            default => 1.1,
        };

        if ($avgThinkSeconds !== null) {
            if ($avgThinkSeconds >= 45.0) {
                return max($tier, 1.85);
            }
            if ($avgThinkSeconds >= 25.0) {
                return max($tier, 1.45);
            }
        }

        return $tier;
    }

    private function historicalMedianSeconds(QaRun $run): ?int
    {
        if (! $run->project_id) {
            return null;
        }

        $durations = QaRun::query()
            ->where('project_id', $run->project_id)
            ->where('run_mode', $run->run_mode)
            ->whereKeyNot($run->id)
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->whereIn('status', ['completed', 'report_ready', 'suggestion_ready', 'ready_to_publish', 'ready_for_review'])
            ->latest('id')
            ->limit(8)
            ->get(['started_at', 'finished_at'])
            ->map(static fn (QaRun $prior): int => max(15, (int) $prior->started_at->diffInSeconds($prior->finished_at)))
            ->filter(static fn (int $seconds): bool => $seconds <= 7200)
            ->sort()
            ->values()
            ->all();

        $count = count($durations);
        if ($count === 0) {
            return null;
        }

        return $durations[intdiv($count, 2)];
    }

    private function formatRange(int $minSeconds, int $maxSeconds, bool $isTotal): string
    {
        if ($maxSeconds < 60) {
            return __($isTotal ? 'ui.run_progress.dynamic_estimate.under_minute_total' : 'ui.run_progress.dynamic_estimate.under_minute_remaining');
        }
        $minMinutes = max(1, (int) floor($minSeconds / 60));
        $maxMinutes = max($minMinutes + 1, (int) ceil($maxSeconds / 60));

        return __($isTotal ? 'ui.run_progress.dynamic_estimate.range_total' : 'ui.run_progress.dynamic_estimate.range_remaining', [
            'min' => $minMinutes,
            'max' => $maxMinutes,
        ]);
    }
}
