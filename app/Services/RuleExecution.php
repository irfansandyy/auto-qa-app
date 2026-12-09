<?php

namespace App\Services;

use App\Models\QaRun;
use Illuminate\Support\Str;

final class RuleExecution
{
    public const CHECKS = [
        'ui.responsive-reflow' => ['sector' => 'ui', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.programmatic-labels' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.visible-link-destination' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'visible_link'],
        'backend.page-http-response' => ['sector' => 'backend', 'version' => 1, 'prerequisite' => 'document'],
        'readability.php-function-length' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
        'readability.php-parameter-count' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
        'readability.php-block-nesting' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
    ];

    public function snapshot(array $sectors, array $guidance): array
    {
        $catalog = app(QaRuleCatalog::class);
        $results = [];
        foreach ($guidance as $rule) {
            $results[$rule['id']] = [...$rule, 'version' => 1, 'status' => 'guidance_only'];
        }
        foreach (self::CHECKS as $id => $evaluator) {
            if (in_array($evaluator['sector'], $sectors, true) && ($rule = $catalog->find($id))) {
                $results[$id] = [...$rule, ...$evaluator, 'status' => 'pending', 'evidence' => [], 'finding_ids' => []];
            }
        }

        return $results;
    }

    public function document(QaRun $run, array $snapshot): void
    {
        $status = $snapshot['document_status'] ?? null;
        if (! is_int($status) || $status < 100 || $status > 599) {
            return;
        }
        $url = $this->page($snapshot['url'] ?? '');
        $ok = $status >= 200 && $status < 300;
        $this->record($run, 'backend.page-http-response', $ok, ['page' => $url, 'http_status' => $status]);
    }

    public function link(QaRun $run, array $snapshot, string $destination, bool $passed): void
    {
        $this->record($run, 'ux.visible-link-destination', $passed, [
            'page' => $this->page($destination),
            'http_status' => is_int($snapshot['document_status'] ?? null) ? $snapshot['document_status'] : null,
            'visible_content' => ($snapshot['has_visible_content'] ?? false) === true,
        ]);
    }

    public function frontend(QaRun $run, array $measurements, string $url): void
    {
        $viewports = $measurements['viewports'] ?? [];
        if (isset($viewports['desktop']['horizontal_overflow_px'], $viewports['mobile']['horizontal_overflow_px'])) {
            $overflow = max($viewports['desktop']['horizontal_overflow_px'], $viewports['mobile']['horizontal_overflow_px']);
            $this->record($run, 'ui.responsive-reflow', $overflow <= 1, ['page' => $this->page($url), 'overflow_px' => $overflow]);
        }
        if (is_int($measurements['controls_without_labels'] ?? null)) {
            $count = $measurements['controls_without_labels'];
            $this->record($run, 'ux.programmatic-labels', $count === 0, ['page' => $this->page($url), 'unlabeled_controls' => $count]);
        }
    }

    public function readability(QaRun $run, int $filesReviewed, array $findings): void
    {
        if ($filesReviewed < 1) {
            return;
        }
        $reported = array_column(array_column($findings, 'evidence'), 'rule');
        foreach (self::CHECKS as $rule => $check) {
            if ($check['prerequisite'] === 'php_source') {
                $this->record($run, $rule, ! in_array($rule, $reported, true), ['files' => $filesReviewed]);
            }
        }
    }

    public function finalize(QaRun $run, bool $browserObserved): array
    {
        $results = $run->report['rule_results'] ?? [];
        if ($results === []) {
            return [];
        }

        $findings = $run->findings()->get(['id', 'evidence']);
        foreach ($results as $id => &$rule) {
            if ($rule['status'] === 'pending') {
                $rule['status'] = $browserObserved && $rule['prerequisite'] === 'visible_link' ? 'skipped' : 'unavailable';
            }
            if ($rule['status'] === 'failed') {
                $codes = match ($id) {
                    'ui.responsive-reflow' => ['horizontal_overflow'],
                    'ux.programmatic-labels' => ['unlabeled_controls', 'unnamed_buttons', 'placeholder_only_controls'],
                    default => [],
                };
                $rule['finding_ids'] = $findings->filter(fn ($finding): bool => ($finding->evidence['rule'] ?? null) === $id
                    || in_array($finding->evidence['code'] ?? null, $codes, true))->pluck('id')->all();
            }
        }

        return $results;
    }

    private function record(QaRun $run, string $id, bool $passed, array $evidence): void
    {
        $report = $run->report ?? [];
        if (! isset($report['rule_results'][$id])) {
            return;
        }
        $rule = &$report['rule_results'][$id];
        $rule['status'] = $passed && $rule['status'] !== 'failed' ? 'passed' : 'failed';
        $sample = ['passed' => $passed, ...$evidence];
        if (! in_array($sample, $rule['evidence'], true)) {
            if (count($rule['evidence']) < 12) {
                $rule['evidence'][] = $sample;
            } elseif (! $passed) {
                $rule['evidence'][11] = $sample;
            }
        }
        $run->update(['report' => $report]);
    }

    private function page(string $url): string
    {
        return Str::limit(parse_url($url, PHP_URL_PATH) ?: '/', 240);
    }
}
