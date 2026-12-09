<?php

namespace App\Services;

use App\Models\QaRun;
use Illuminate\Support\Str;

final class RuleExecution
{
    public const CHECKS = [
        'security.tls-required' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'headers'],
        'security.content-type-options' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'headers'],
        'security.framing-policy' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'headers'],
        'security.production-debug' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'php_config'],
        'security.cookie-httponly' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'php_config'],
        'security.managed-secrets' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'php_config'],
        'security.dependency-advisories' => ['sector' => 'security', 'version' => 1, 'prerequisite' => 'lockfiles'],
        'ui.responsive-reflow' => ['sector' => 'ui', 'version' => 1, 'prerequisite' => 'viewports'],
        'ui.status-contrast' => ['sector' => 'ui', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.programmatic-labels' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.image-alternatives' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.semantic-headings' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'viewports'],
        'ux.visible-link-destination' => ['sector' => 'ux', 'version' => 1, 'prerequisite' => 'visible_link'],
        'performance.navigation-budget' => ['sector' => 'performance', 'version' => 1, 'prerequisite' => 'performance'],
        'performance.resource-transfer' => ['sector' => 'performance', 'version' => 1, 'prerequisite' => 'performance'],
        'backend.page-http-response' => ['sector' => 'backend', 'version' => 1, 'prerequisite' => 'document'],
        'backend.error-classification' => ['sector' => 'backend', 'version' => 1, 'prerequisite' => 'php_source'],
        'database.migration-forward-compatibility' => ['sector' => 'database', 'version' => 1, 'prerequisite' => 'migrations'],
        'database.foreign-key-coverage' => ['sector' => 'database', 'version' => 1, 'prerequisite' => 'migrations'],
        'database.repeated-query-cardinality' => ['sector' => 'database', 'version' => 1, 'prerequisite' => 'php_source'],
        'readability.php-function-length' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
        'readability.php-parameter-count' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
        'readability.php-block-nesting' => ['sector' => 'readability', 'version' => 1, 'prerequisite' => 'php_source'],
    ];

    /** @var array<string, list<string>> */
    private const RULE_ALIASES = [
        'security.tls-required' => ['https'],
        'security.content-type-options' => ['nosniff'],
        'security.framing-policy' => ['frame_restriction'],
        'security.production-debug' => ['debug_default'],
        'security.cookie-httponly' => ['session_httponly_disabled'],
        'security.managed-secrets' => ['literal_credential'],
        'ui.responsive-reflow' => ['horizontal_overflow'],
        'ui.status-contrast' => ['low_contrast_sample'],
        'ux.programmatic-labels' => ['unlabeled_controls', 'unnamed_buttons', 'placeholder_only_controls'],
        'ux.image-alternatives' => ['missing_image_alt'],
        'ux.semantic-headings' => ['missing_main_heading'],
        'performance.navigation-budget' => ['response_start_ms', 'dom_content_loaded_ms'],
        'performance.resource-transfer' => ['resource_count', 'measured_transfer_bytes'],
        'backend.error-classification' => ['empty_catch', 'debug_output'],
        'database.migration-forward-compatibility' => ['destructive_forward_migration'],
        'database.foreign-key-coverage' => ['review_foreign_key_constraint'],
        'database.repeated-query-cardinality' => ['query_inside_loop'],
    ];

    public function snapshot(array $sectors, array $guidance = []): array
    {
        $catalog = app(QaRuleCatalog::class);
        $results = [];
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
        $page = $this->page($url);
        $viewports = $measurements['viewports'] ?? [];
        $findings = is_array($measurements['findings'] ?? null) ? $measurements['findings'] : [];
        $codes = array_values(array_filter(array_column($findings, 'code'), 'is_string'));
        $entries = [];

        if (isset($viewports['desktop']['horizontal_overflow_px'], $viewports['mobile']['horizontal_overflow_px'])) {
            $overflow = max($viewports['desktop']['horizontal_overflow_px'], $viewports['mobile']['horizontal_overflow_px']);
            $entries[] = ['id' => 'ui.responsive-reflow', 'passed' => $overflow <= 1, 'evidence' => ['page' => $page, 'overflow_px' => $overflow]];
        }
        if (is_array($viewports) && $viewports !== []) {
            $entries[] = ['id' => 'ui.status-contrast', 'passed' => ! in_array('low_contrast_sample', $codes, true), 'evidence' => ['page' => $page]];
            $entries[] = ['id' => 'ux.image-alternatives', 'passed' => ! in_array('missing_image_alt', $codes, true), 'evidence' => ['page' => $page]];
            $entries[] = ['id' => 'ux.semantic-headings', 'passed' => ! in_array('missing_main_heading', $codes, true), 'evidence' => ['page' => $page]];
        }
        if (is_int($measurements['controls_without_labels'] ?? null)) {
            $count = $measurements['controls_without_labels'];
            $labelFailed = $count > 0 || array_intersect($codes, ['unlabeled_controls', 'unnamed_buttons', 'placeholder_only_controls']) !== [];
            $entries[] = ['id' => 'ux.programmatic-labels', 'passed' => ! $labelFailed, 'evidence' => ['page' => $page, 'unlabeled_controls' => $count]];
        }

        $this->recordMany($run, $entries);
    }

    public function hardening(QaRun $run, array $signals, string $targetMode, string $url): void
    {
        if ($signals === []) {
            return;
        }

        $page = $this->page($url);
        $entries = [];
        if ($targetMode === 'local') {
            $entries[] = ['id' => 'security.tls-required', 'skip' => 'local_tls'];
        } elseif (is_bool($signals['https'] ?? null)) {
            $entries[] = ['id' => 'security.tls-required', 'passed' => $signals['https'] === true, 'evidence' => ['page' => $page]];
        }
        if (is_bool($signals['nosniff'] ?? null)) {
            $entries[] = ['id' => 'security.content-type-options', 'passed' => $signals['nosniff'] === true, 'evidence' => ['page' => $page]];
        }
        if (is_bool($signals['frame_restriction'] ?? null)) {
            $entries[] = ['id' => 'security.framing-policy', 'passed' => $signals['frame_restriction'] === true, 'evidence' => ['page' => $page]];
        }

        $this->recordMany($run, $entries);
    }

    public function performance(QaRun $run, array $metrics, string $url): void
    {
        if ($metrics === []) {
            return;
        }

        $page = $this->page($url);
        $entries = [];
        if (isset($metrics['response_start_ms']) || isset($metrics['dom_content_loaded_ms'])) {
            $passed = ($metrics['response_start_ms'] ?? 0) <= 800 && ($metrics['dom_content_loaded_ms'] ?? 0) <= 2500;
            $entries[] = ['id' => 'performance.navigation-budget', 'passed' => $passed, 'evidence' => ['page' => $page]];
        }
        if (isset($metrics['resource_count']) || isset($metrics['measured_transfer_bytes'])) {
            $passed = ($metrics['resource_count'] ?? 0) <= 100 && ($metrics['measured_transfer_bytes'] ?? 0) <= 1_500_000;
            $entries[] = ['id' => 'performance.resource-transfer', 'passed' => $passed, 'evidence' => ['page' => $page]];
        }

        $this->recordMany($run, $entries);
    }

    public function readability(QaRun $run, int $filesReviewed, array $findings): void
    {
        if ($filesReviewed < 1) {
            return;
        }
        $reported = array_column(array_column($findings, 'evidence'), 'rule');
        $entries = [];
        foreach (self::CHECKS as $rule => $check) {
            if ($check['sector'] === 'readability') {
                $entries[] = ['id' => $rule, 'passed' => ! in_array($rule, $reported, true), 'evidence' => ['files' => $filesReviewed]];
            }
        }
        $this->recordMany($run, $entries);
    }

    public function repository(QaRun $run, array $coverage, array $findings): void
    {
        $reportedRules = array_values(array_filter(array_column(array_column($findings, 'evidence'), 'rule'), 'is_string'));
        $reportedCategories = array_values(array_filter(array_column(array_column($findings, 'evidence'), 'category'), 'is_string'));
        $entries = [];

        $configStatus = $coverage['configuration_status'] ?? 'disabled';
        $configRules = ['security.production-debug' => 'debug_default', 'security.cookie-httponly' => 'session_httponly_disabled', 'security.managed-secrets' => 'literal_credential'];
        if ($configStatus === 'not_connected') {
            foreach (array_keys($configRules) as $ruleId) {
                $entries[] = ['id' => $ruleId, 'skip' => 'no_repository'];
            }
        } elseif ($configStatus === 'empty') {
            foreach (array_keys($configRules) as $ruleId) {
                $entries[] = ['id' => $ruleId, 'skip' => 'no_laravel_config'];
            }
        } elseif (in_array($configStatus, ['reviewed', 'partial'], true)) {
            foreach ($configRules as $ruleId => $internalRule) {
                $entries[] = ['id' => $ruleId, 'passed' => ! in_array($internalRule, $reportedRules, true), 'evidence' => []];
            }
        }

        $advisoryStatus = $coverage['advisory_status'] ?? 'disabled';
        if ($advisoryStatus === 'not_connected') {
            $entries[] = ['id' => 'security.dependency-advisories', 'skip' => 'no_repository'];
        } elseif ($advisoryStatus === 'no_supported_lockfiles') {
            $entries[] = ['id' => 'security.dependency-advisories', 'skip' => 'no_lockfiles'];
        } elseif (in_array($advisoryStatus, ['reviewed', 'partial'], true)) {
            $entries[] = ['id' => 'security.dependency-advisories', 'passed' => ! in_array('dependency', $reportedCategories, true), 'evidence' => []];
        }

        $sourceStatus = $coverage['source_status'] ?? 'disabled';
        if ($sourceStatus === 'not_connected') {
            $entries[] = ['id' => 'backend.error-classification', 'skip' => 'no_repository'];
        } elseif ($sourceStatus === 'empty') {
            $entries[] = ['id' => 'backend.error-classification', 'skip' => 'no_php_source'];
        } elseif (in_array($sourceStatus, ['reviewed', 'partial'], true)) {
            $passed = ! in_array('empty_catch', $reportedRules, true) && ! in_array('debug_output', $reportedRules, true);
            $entries[] = ['id' => 'backend.error-classification', 'passed' => $passed, 'evidence' => ['files' => (int) ($coverage['files_reviewed'] ?? 0)]];
        }

        $dbStatus = $coverage['database_status'] ?? 'disabled';
        $dbRules = ['database.migration-forward-compatibility' => 'destructive_forward_migration', 'database.foreign-key-coverage' => 'review_foreign_key_constraint'];
        if ($dbStatus === 'not_connected') {
            foreach (array_keys($dbRules) as $ruleId) {
                $entries[] = ['id' => $ruleId, 'skip' => 'no_repository'];
            }
        } elseif ($dbStatus === 'empty') {
            foreach (array_keys($dbRules) as $ruleId) {
                $entries[] = ['id' => $ruleId, 'skip' => 'no_migrations'];
            }
        } elseif (in_array($dbStatus, ['reviewed', 'partial'], true)) {
            foreach ($dbRules as $ruleId => $internalRule) {
                $entries[] = ['id' => $ruleId, 'passed' => ! in_array($internalRule, $reportedRules, true), 'evidence' => []];
            }
        }

        $queryStatus = $coverage['query_status'] ?? 'disabled';
        if ($queryStatus === 'not_connected') {
            $entries[] = ['id' => 'database.repeated-query-cardinality', 'skip' => 'no_repository'];
        } elseif ($queryStatus === 'empty') {
            $entries[] = ['id' => 'database.repeated-query-cardinality', 'skip' => 'no_php_source'];
        } elseif (in_array($queryStatus, ['reviewed', 'partial'], true)) {
            $entries[] = ['id' => 'database.repeated-query-cardinality', 'passed' => ! in_array('query_inside_loop', $reportedRules, true), 'evidence' => ['files' => (int) ($coverage['query_files_reviewed'] ?? 0)]];
        }

        $readabilityStatus = $coverage['readability_status'] ?? 'disabled';
        if ($readabilityStatus === 'not_connected') {
            foreach (self::CHECKS as $rule => $check) {
                if ($check['sector'] === 'readability') {
                    $entries[] = ['id' => $rule, 'skip' => 'no_repository'];
                }
            }
        } elseif ($readabilityStatus === 'empty') {
            foreach (self::CHECKS as $rule => $check) {
                if ($check['sector'] === 'readability') {
                    $entries[] = ['id' => $rule, 'skip' => 'no_php_source'];
                }
            }
        }

        $this->recordMany($run, $entries);

        if (in_array($readabilityStatus, ['reviewed', 'partial'], true)) {
            $this->readability($run, (int) ($coverage['readability_files_reviewed'] ?? 0), $findings);
        }
    }

    public function skip(QaRun $run, string $id, string $reason): void
    {
        $this->recordMany($run, [['id' => $id, 'skip' => $reason]]);
    }

    public function finalize(QaRun $run, bool $browserObserved): array
    {
        $results = $run->report['rule_results'] ?? [];
        if ($results === []) {
            return [];
        }

        $findings = $run->findings()->get(['id', 'evidence']);
        foreach ($results as $id => &$rule) {
            if (($rule['status'] ?? null) === 'guidance_only') {
                unset($results[$id]);

                continue;
            }
            if (($rule['status'] ?? null) === 'pending') {
                if ($browserObserved && ($rule['prerequisite'] ?? null) === 'visible_link') {
                    $rule['status'] = 'skipped';
                    $rule['reason'] = 'no_visible_link';
                } else {
                    $rule['status'] = 'unavailable';
                    $rule['reason'] = 'unavailable_prerequisite';
                }
            }
            if (($rule['status'] ?? null) === 'failed') {
                $aliases = self::RULE_ALIASES[$id] ?? [];
                $rule['finding_ids'] = $findings->filter(function ($finding) use ($id, $aliases): bool {
                    $findingRule = $finding->evidence['rule'] ?? null;
                    $findingCode = $finding->evidence['code'] ?? null;
                    $findingCategory = $finding->evidence['category'] ?? null;

                    return $findingRule === $id
                        || ($id === 'security.dependency-advisories' && $findingCategory === 'dependency')
                        || in_array($findingRule, $aliases, true)
                        || in_array($findingCode, $aliases, true);
                })->pluck('id')->all();
            }
        }

        return $results;
    }

    private function record(QaRun $run, string $id, bool $passed, array $evidence): void
    {
        $this->recordMany($run, [['id' => $id, 'passed' => $passed, 'evidence' => $evidence]]);
    }

    /** @param list<array{id: string, passed?: bool, evidence?: array, skip?: string}> $entries */
    private function recordMany(QaRun $run, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $report = $run->report ?? [];
        if (! is_array($report['rule_results'] ?? null)) {
            return;
        }

        $changed = false;
        foreach ($entries as $entry) {
            $id = $entry['id'];
            if (! isset($report['rule_results'][$id])) {
                continue;
            }
            $rule = &$report['rule_results'][$id];
            if (isset($entry['skip'])) {
                if (($rule['status'] ?? null) === 'pending') {
                    $rule['status'] = 'skipped';
                    $rule['reason'] = $entry['skip'];
                    $changed = true;
                }

                continue;
            }

            $passed = (bool) ($entry['passed'] ?? false);
            $rule['status'] = $passed && ($rule['status'] ?? null) !== 'failed' ? 'passed' : 'failed';
            unset($rule['reason']);
            $evidence = $entry['evidence'] ?? [];
            $sample = ['passed' => $passed, ...$evidence];
            if (! in_array($sample, $rule['evidence'], true)) {
                if (count($rule['evidence']) < 12) {
                    $rule['evidence'][] = $sample;
                } elseif (! $passed) {
                    $rule['evidence'][11] = $sample;
                }
            }
            $changed = true;
        }

        if ($changed) {
            $run->update(['report' => $report]);
        }
    }

    private function page(string $url): string
    {
        return Str::limit(parse_url($url, PHP_URL_PATH) ?: '/', 240);
    }
}
