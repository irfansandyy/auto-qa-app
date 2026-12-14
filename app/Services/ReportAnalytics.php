<?php

namespace App\Services;

use App\Models\QaRun;

class ReportAnalytics
{
    public function forRun(QaRun $run): array
    {
        $current = $this->metrics($run);
        $previous = QaRun::query()->where('project_id', $run->project_id)
            ->where('number', '<', $run->number)
            ->whereIn('status', ['completed', 'report_ready', 'suggestion_ready', 'ready_to_publish', 'ready_for_review'])
            ->whereNotNull('report')->orderByDesc('number')->first();
        $baseline = $previous ? $this->metrics($previous) : null;

        return $current + ['previous' => $baseline, 'delta' => $current['score'] !== null && isset($baseline['score'])
            ? round($current['score'] - $baseline['score'], 1) : null];
    }

    public function cacheKey(QaRun $run, array $data): string
    {
        return 'qa-brief:'.$run->id.':'.app()->getLocale().':'.hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function metrics(QaRun $run): array
    {
        $passed = $failed = $skipped = 0;
        $rows = $run->report['guided_scenarios'] ?? [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            match ($row['status'] ?? null) {
                'passed' => $passed++,
                'failed' => $failed++,
                default => $skipped++,
            };
        }
        $severity = array_fill_keys(['critical', 'high', 'medium', 'low', 'other'], 0);
        foreach ($run->findings as $finding) {
            $level = strtolower((string) $finding->severity);
            $severity[isset($severity[$level]) ? $level : 'other']++;
        }
        $score = ($passed + $failed) ? round(100 * $passed / ($passed + $failed), 1) : null;

        return compact('passed', 'failed', 'skipped', 'score', 'severity') + [
            'number' => $run->number, 'total' => array_sum($severity),
        ];
    }
}
