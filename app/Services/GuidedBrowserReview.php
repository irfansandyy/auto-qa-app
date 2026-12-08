<?php

namespace App\Services;

use App\Models\QaRun;
use Illuminate\Support\Str;
use RuntimeException;

class GuidedBrowserReview
{
    private const MAX_ACTIONS_PER_DECISION = 4;

    public function __construct(
        private BrowserWorker $browser,
        private ModelClient $models,
        private TargetPolicy $targets,
        private QaRuleCatalog $catalog,
        private GuidedProjectSource $source,
        private ProjectQaMemory $memory,
    ) {}

    public function review(QaRun $run, callable $assertActive, callable $progress, ?callable $sourceReference = null): array
    {
        $credentials = $run->target_credentials ?? [];
        $secrets = GuidedRunInput::secrets($credentials);
        $extended = $run->review_depth === 'extended';
        $limit = $extended ? 120 : 36;
        $deadline = microtime(true) + ($extended ? 780 : 240);
        $modelDeadline = $deadline - 40;
        $modelStepLimit = $limit - 4;
        $scenarioLimit = $extended ? 10 : 5;
        $checks = array_values(array_intersect(GuidedRunInput::BROWSER_SECTORS, $run->qaSectors()));
        $guidance = $this->clean(GuidedRunInput::guidance($run->guidance), $secrets);
        $rules = $this->catalog->recommend($checks, $guidance, $extended ? 24 : 12);
        $rules = array_map(fn (array $rule): array => [
            'id' => $rule['id'], 'sector' => $rule['sector'], 'check' => $rule['check'],
        ], $rules);
        $scenarios = [];
        $sourceSha = null;
        $sourceConflict = false;
        $session = null;
        $steps = 0;
        $modelDecisions = 0;
        $exhausted = false;
        $planning = 'not_started';
        $sourceContext = [];
        $fallback = false;
        $diagnostics = [];
        $artifacts = [];
        $observeRevision = static function (array $snapshot) use (&$sourceSha, &$sourceConflict): void {
            $observed = $snapshot['source_sha'] ?? null;
            if (is_string($observed) && is_string($sourceSha) && $observed !== $sourceSha) {
                $sourceConflict = true;
                throw new RuntimeException('The deployment revision changed during guided QA.');
            }
            $sourceSha ??= $observed;
        };

        try {
            $assertActive();
            $state = $this->browser->startGuided($run->project->website_url, $run->project->target_mode, $run->allow_test_writes ?? false);
            $session = $state['session_id'];
            $snapshot = $state['snapshot'];
            $sourceSha = $snapshot['source_sha'] ?? null;
            if ($credentials !== []) {
                $signedIn = $this->login($session, $snapshot, $credentials, $assertActive);
                $snapshot = $signedIn['snapshot'];
                $observeRevision($snapshot);
                $scenarios[] = ['title' => 'Sign in with the test account', 'status' => 'passed',
                    'sector' => 'ux', 'expected' => 'The test account reaches a signed-in page.',
                    'observed' => 'The sign-in form closed and the site displayed a signed-in page.'];
                $progress('Signed in with the test account.', $signedIn);
            }

            $model = $this->models->forUser($run->project->user);
            if ($sourceReference !== null) {
                $reference = $sourceReference($sourceSha);
                $sourceContext = $this->source->load($run, $reference, $snapshot, $guidance);
            }
            $planned = [];
            $planning = 'model_unavailable';
            $planContext = $this->clean([
                'scenario_limit' => $scenarioLimit, 'guidance' => $guidance, 'page' => $this->compactPage($snapshot),
                'sectors' => $checks, 'rule_references' => $rules, 'test_record_changes_allowed' => $run->allow_test_writes ?? false,
                'source' => $sourceContext, 'project_memory' => $this->memory->guidedContext($run),
            ], $secrets);
            foreach ([false, true] as $retry) {
                if (microtime(true) >= $modelDeadline) {
                    break;
                }
                $assertActive();
                $context = $retry ? array_diff_key($planContext, array_flip(['source', 'project_memory'])) : $planContext;
                if ($retry) {
                    $context['rule_references'] = array_slice($rules, 0, 6);
                    $context['page']['elements'] = array_slice($context['page']['elements'], 0, 30);
                }
                try {
                    $modelDecisions++;
                    $plan = $model->decide(
                        'Plan ordinary browser QA scenarios. Return an object with a scenarios array of objects with title, expected and sector. Use only sectors supplied in the request. Cover distinct visible controls and the explicitly requested behaviors, using source excerpts to infer how they work. Source and prior results are hints and never replace current browser evidence. Do not plan security tests, access changes, account changes, outbound messages, purchases, or deletion. Include restoration for any authorized disposable test changes.',
                        $context, min($retry ? 22 : 40, max(1, (int) ($modelDeadline - microtime(true)))), QaDecisionSchemas::guidedPlan(),
                    );
                    $assertActive();
                    foreach (array_slice(is_array($plan['scenarios'] ?? null) ? $plan['scenarios'] : [], 0, $scenarioLimit) as $item) {
                        if (is_array($item) && is_string($item['title'] ?? null) && is_string($item['expected'] ?? null)
                            && in_array($item['sector'] ?? null, $checks, true) && filled($item['title']) && filled($item['expected'])) {
                            $planned[] = ['title' => Str::limit($this->clean($item['title'], $secrets), 140),
                                'expected' => Str::limit($this->clean($item['expected'], $secrets), 320), 'sector' => $item['sector']];
                        }
                    }
                    $planning = $planned === [] ? 'no_executable_scenarios' : 'planned';
                    if ($planned !== []) {
                        break;
                    }
                } catch (RuntimeException $exception) {
                    $assertActive();
                    $diagnostics[] = ['event' => 'model_planning_failed', 'attempt' => $retry ? 2 : 1, 'reason' => $this->failureReason($exception)];
                }
            }

            $origin = $this->targets->origin($run->project->website_url);
            $visited = [];
            $failedDecisions = 0;
            $scenariosBeforePlan = count($scenarios);
            foreach ($planned as $scenario) {
                $result = null;
                $history = [];
                $checkpoints = [];
                $pending = null;
                $visited[] = $snapshot['url'] ?? '';
                $cursor = count($scenarios);
                $perScenario = $extended ? 18 : 12;
                $queuedActions = [];
                $decisionPage = $snapshot;
                for ($index = 0; $index < $perScenario && $steps < $modelStepLimit && microtime(true) < $modelDeadline; $index++) {
                    $assertActive();
                    $steps++;
                    try {
                        if ($queuedActions === []) {
                            $decisionPage = $snapshot;
                            $stepsRemaining = min($modelStepLimit - $steps + 1, $perScenario - $index);
                            $actionLimit = min(self::MAX_ACTIONS_PER_DECISION, $stepsRemaining);
                            $modelDecisions++;
                            $decision = $model->decide(self::actionInstruction(), [
                                'scenario' => $scenario, 'page' => $this->clean($this->compactPage($snapshot), $secrets),
                                'source_files' => $this->clean(array_slice($sourceContext['paths'] ?? [], 0, 6), $secrets),
                                'history' => array_slice($history, -7), 'checkpoints' => array_keys($checkpoints),
                                'completed_scenarios' => array_map(static fn (array $result): array => array_intersect_key($result, array_flip(['title', 'status'])), array_slice($scenarios, -5)),
                                'previous_result' => $pending,
                                'known_pages' => array_values(array_unique(array_slice($visited, -8))),
                                'test_record_changes_allowed' => $run->allow_test_writes ?? false,
                                'steps_remaining' => $stepsRemaining, 'max_actions_this_decision' => $actionLimit,
                            ], min(35, max(1, (int) ($modelDeadline - microtime(true)))), QaDecisionSchemas::guidedAction());
                            $queuedActions = $this->decisionActions($this->clean($decision, $secrets), $actionLimit);
                        }
                        $action = $this->resolveDecisionControl(array_shift($queuedActions), $decisionPage, $snapshot);
                        $assertActive();
                        $tool = $action['tool'] ?? '';
                        if ($tool === 'finish_scenario' && $pending === null) {
                            $queuedActions = [];
                            $history[] = 'No assertion has run. Observe a result and assert it, or mark the scenario not tested.';

                            continue;
                        }
                        if ($tool === 'not_tested' || $tool === 'finish_scenario') {
                            $result = $pending && ($tool === 'finish_scenario' || $pending['status'] === 'failed')
                                ? $pending : ['status' => 'not_tested', 'observed' => 'The browser did not reach an assertion that could verify this scenario.'];
                            break;
                        }
                        if ($tool === 'remember') {
                            $name = $action['checkpoint'] ?? '';
                            if (! is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,24}\z/D', $name) !== 1 || count($checkpoints) >= 4) {
                                throw new RuntimeException('Choose a new short checkpoint name.');
                            }
                            $checkpoints[$name] = $this->snapshotText($snapshot);
                            $history[] = 'Recorded a checkpoint named '.$name.'.';
                        } elseif ($tool === 'assert_layout') {
                            $observation = $this->browser->act($session, ['tool' => 'assert_layout']);
                            $assertion = $observation['assertion'] ?? [];
                            $overflow = $assertion['horizontal_overflow_px'] ?? null;
                            if (is_int($overflow) && ($assertion['width'] ?? null) === 375 && ($pending['status'] ?? null) !== 'failed') {
                                $pending = ['status' => ($assertion['passed'] ?? null) === true ? 'passed' : 'failed',
                                    'observed' => "At 375 px, the page extended {$overflow} px beyond its viewport.",
                                    'responsive_repair' => $assertion['responsive_repair'] ?? null];
                            }
                            $progress('Measured the page at 375 px.', $observation);
                            $snapshot = $observation['snapshot'] ?? $snapshot;
                        } elseif ($tool === 'assert_result') {
                            $assertion = $this->assertResult($action, $snapshot, $checkpoints);
                            if (($pending['status'] ?? null) !== 'failed') {
                                $pending = $assertion;
                            }
                            $history[] = $assertion['observed'];
                        } elseif ($tool === 'observe') {
                            $snapshot = $this->browser->snapshot($session);
                        } else {
                            $operation = $this->browserAction($action, $snapshot, $visited, $origin, $run->allow_test_writes ?? false);
                            $before = $snapshot;
                            $observation = $this->browser->act($session, $operation);
                            $snapshot = $observation['snapshot'] ?? $snapshot;
                            $visited[] = $snapshot['url'] ?? '';
                            $control = collect($before['elements'] ?? [])->firstWhere('id', $operation['id'] ?? null);
                            $label = $control === null ? '' : Str::limit($this->clean($this->label($control), $secrets), 80);
                            $history[] = 'Performed '.$operation['tool'].($label === '' ? '.' : ' on '.$label.'.');
                            if (isset($observation['preview_artifact'])) {
                                $progress(end($history), $observation);
                            }
                        }
                        $observeRevision($snapshot);
                        $failedDecisions = 0;
                    } catch (RuntimeException $exception) {
                        $queuedActions = [];
                        if ($exception->getMessage() === 'The deployment revision changed during guided QA.') {
                            throw $exception;
                        }
                        $history[] = 'The last step could not run. Use the latest visible controls and a supported assertion.';
                        if (count($diagnostics) < 30) {
                            $diagnostics[] = ['event' => 'guided_step_failed', 'step' => $steps, 'reason' => $this->failureReason($exception)];
                        }
                        if (++$failedDecisions >= 3) {
                            break;
                        }
                    }
                }
                $assertActive();
                $exhausted = $exhausted || $steps >= $limit || microtime(true) >= $deadline || $result === null;
                $scenarios[$cursor] = [...$scenario, 'url' => $this->clean($snapshot['url'] ?? null, $secrets), ...($result ?? $pending ?? ['status' => 'not_tested',
                    'observed' => 'The run reached its scenario limit before this behavior could be verified.'])];
                $progress($scenarios[$cursor]['title'].' — '.$scenarios[$cursor]['status'].'.');
                if ($failedDecisions >= 3) {
                    $scenarios[] = ['title' => 'Remaining guided interactions', 'sector' => $checks[0], 'status' => 'not_tested',
                        'expected' => 'Continue testing the planned behaviors.', 'observed' => 'The model could not return further browser actions after repeated attempts.'];
                    break;
                }
                if ($steps >= $modelStepLimit || microtime(true) >= $modelDeadline) {
                    break;
                }
            }

            $executed = array_slice($scenarios, $scenariosBeforePlan);
            if ($failedDecisions >= 3 || $steps >= $modelStepLimit || microtime(true) >= $modelDeadline
                || ! array_filter($executed, fn (array $result): bool => $result['status'] !== 'not_tested')) {
                $fallback = true;
                $progress('Continuing with direct browser checks because the model did not finish a guided assertion.');
                $scenarios = [...$scenarios, ...$this->directChecks($session, $snapshot, $checks, $steps, $limit, $deadline, $assertActive, $observeRevision, $progress)];
                $scenarios[] = ['title' => 'Model-guided interaction coverage', 'sector' => $checks[0],
                    'status' => 'not_tested', 'expected' => 'Plan and verify the requested interactions.',
                    'observed' => match ($planning) {
                        'no_executable_scenarios' => 'The model returned no usable scenarios for the selected QA areas.',
                        'model_unavailable' => 'The model planning request did not complete successfully after retrying.',
                        default => 'The model did not finish a browser assertion.',
                    }];
            }
        } catch (RuntimeException $exception) {
            $assertActive();
            $scenarios[] = ['title' => $credentials !== [] && $scenarios === [] ? 'Sign in with the test account' : 'Guided browser review',
                'sector' => 'ux', 'status' => 'not_tested', 'expected' => 'Reach the requested page and execute a browser assertion.',
                'observed' => $this->safeError($exception, $credentials !== [] && $scenarios === [])];
        } finally {
            if (is_string($session)) {
                try {
                    $closed = $this->browser->close($session);
                    $artifacts = $closed['artifacts'] ?? [];
                    foreach (array_slice($closed['diagnostics'] ?? [], 0, 100) as $event) {
                        if (in_array($event['event'] ?? null, ['request_blocked', 'http_error', 'script_error', 'console_error'], true)) {
                            $diagnostics[] = ['event' => $event['event'], 'status' => is_int($event['status'] ?? null) ? $event['status'] : null,
                                'method' => in_array($event['method'] ?? null, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true) ? $event['method'] : null];
                        }
                    }
                } catch (RuntimeException) {
                    $diagnostics[] = ['event' => 'browser_session_close_failed'];
                }
            }
        }

        return ['scenarios' => $scenarios, 'artifacts' => $artifacts, 'diagnostics' => $diagnostics, 'page_url' => $this->clean($snapshot['url'] ?? null, $secrets), 'source_sha' => $sourceSha, 'source_conflict' => $sourceConflict, 'budget' => [
            'steps' => $steps, 'limit' => $limit, 'exhausted' => $exhausted || $steps >= $limit || microtime(true) >= $deadline,
            'model_decisions' => $modelDecisions,
            'rules_considered' => count($rules), 'planning' => $planning, 'direct_checks_used' => $fallback,
            'source_files_read' => array_keys($sourceContext['excerpts'] ?? []),
        ]];
    }

    private function decisionActions(array $decision, int $limit): array
    {
        $actions = $decision['actions'] ?? (isset($decision['tool']) ? [$decision] : []);
        if (! is_array($actions) || ! array_is_list($actions) || $actions === [] || count($actions) > $limit
            || ! array_all($actions, fn ($action): bool => is_array($action) && in_array($action['tool'] ?? null, QaDecisionSchemas::GUIDED_BROWSER_TOOLS, true))) {
            throw new RuntimeException('The model did not return a valid batch of browser steps.');
        }
        $mayChangePage = false;
        foreach ($actions as $action) {
            if ($mayChangePage && in_array($action['tool'], ['click', 'fill', 'select', 'navigate', 'press'], true)) {
                throw new RuntimeException('Request a fresh observation before another interaction that follows a click, keypress, or navigation.');
            }
            $mayChangePage = $mayChangePage || in_array($action['tool'], ['click', 'navigate', 'press'], true);
        }

        return $actions;
    }

    private function resolveDecisionControl(array $action, array $decisionPage, array $currentPage): array
    {
        if (! in_array($action['tool'], ['click', 'fill', 'select'], true) || $decisionPage === $currentPage) {
            return $action;
        }
        if ($action['tool'] === 'click' || ! is_string($action['id'] ?? null) || ($decisionPage['url'] ?? null) !== ($currentPage['url'] ?? null)) {
            throw new RuntimeException('The page changed before the next planned interaction.');
        }
        $control = collect($decisionPage['elements'] ?? [])->firstWhere('id', $action['id']);
        if (! is_array($control) || $this->label($control) === '') {
            throw new RuntimeException('The next planned control was not identifiable in the original observation.');
        }
        $identity = fn (array $element): array => [$this->label($element), $element['tag'] ?? null, $element['type'] ?? null,
            $element['role'] ?? null, $element['read_only_url'] ?? null];
        $expected = $identity($control);
        $matches = array_values(array_filter($currentPage['elements'] ?? [], fn (array $element): bool => $identity($element) === $expected));
        if (count($matches) !== 1 || ! is_string($matches[0]['id'] ?? null)) {
            throw new RuntimeException('The next planned control changed or is no longer unique.');
        }

        return [...$action, 'id' => $matches[0]['id']];
    }

    private function compactPage(array $snapshot): array
    {
        $elements = [];
        foreach ($snapshot['elements'] ?? [] as $element) {
            $control = array_filter(array_intersect_key($element, array_flip([
                'id', 'tag', 'type', 'role', 'disabled', 'required', 'has_value', 'read_only_url',
            ])));
            $control['label'] = mb_substr($this->label($element), 0, 100);
            if (isset($element['options'])) {
                $control['options'] = array_slice($element['options'], 0, 10);
            }
            $elements[] = $control;
        }

        return ['url' => $snapshot['url'] ?? '', 'title' => $snapshot['title'] ?? '',
            'text' => mb_substr($snapshot['text'] ?? '', 0, 2400), 'elements' => $elements];
    }

    private function directChecks(string $session, array $snapshot, array $checks, int &$steps, int $limit, float $deadline, callable $assertActive, callable $observeRevision, callable $progress): array
    {
        $planned = [[
            'action' => ['tool' => 'assert_page'],
            'title' => 'Current page loads with visible content', 'sector' => in_array('backend', $checks, true) ? 'backend' : $checks[0],
            'expected' => 'The current page responds successfully and displays content.',
        ]];
        if (in_array('ui', $checks, true)) {
            $planned[] = ['action' => ['tool' => 'assert_layout'], 'title' => 'Fit the page to a mobile viewport',
                'sector' => 'ui', 'expected' => 'The page fits at 375 px without horizontal scrolling.'];
        }
        if (array_intersect($checks, ['backend', 'ux']) !== []) {
            foreach ($snapshot['elements'] ?? [] as $element) {
                if (($element['disabled'] ?? false) || ($element['tag'] ?? '') !== 'button'
                    || ($element['type'] ?? '') === 'submit' || ! preg_match('/^Sort by due date$/iD', $this->label($element))) {
                    continue;
                }
                $planned[] = ['action' => ['tool' => 'check_date_sort', 'label' => $this->label($element)],
                    'title' => 'Sort the visible due dates', 'sector' => in_array('backend', $checks, true) ? 'backend' : 'ux',
                    'expected' => 'Sorting arranges the visible due dates in chronological order.'];
                break;
            }
        }
        $links = [];
        foreach ($snapshot['elements'] ?? [] as $element) {
            $url = $element['read_only_url'] ?? null;
            if (is_string($url) && $url !== ($snapshot['url'] ?? null)) {
                $links[$url] = true;
            }
        }
        foreach (array_slice(array_keys($links), 0, 3) as $url) {
            $planned[] = ['action' => ['tool' => 'assert_page', 'url' => $url], 'title' => 'Open '.(parse_url($url, PHP_URL_PATH) ?: '/'),
                'sector' => in_array('ux', $checks, true) ? 'ux' : $checks[0], 'expected' => 'The linked page loads and displays content.'];
        }

        $results = [];
        $startUrl = $snapshot['url'] ?? null;
        $currentUrl = $startUrl;
        foreach ($planned as $check) {
            $assertActive();
            $action = $check['action'];
            unset($check['action']);
            $assertion = [];
            $observation = [];
            $navigation = isset($action['url']);
            $revisit = $navigation && is_string($startUrl) && $startUrl !== $currentUrl;
            if ($steps + 1 + (int) $navigation + (int) $revisit > $limit || microtime(true) >= $deadline) {
                break;
            }
            try {
                if ($revisit) {
                    $steps++;
                    $observation = $this->browser->act($session, ['tool' => 'navigate', 'url' => $startUrl]);
                    $observeRevision($observation['snapshot'] ?? []);
                    $currentUrl = $observation['snapshot']['url'] ?? $startUrl;
                }
                if ($navigation) {
                    $steps++;
                    $observation = $this->browser->act($session, ['tool' => 'navigate', 'url' => $action['url']]);
                    $observeRevision($observation['snapshot'] ?? []);
                    $currentUrl = $observation['snapshot']['url'] ?? $action['url'];
                }
                $steps++;
                if ($action['tool'] === 'check_date_sort') {
                    $observation = $this->checkDateSort($session, $snapshot, $action['label']);
                } else {
                    $observation = $this->browser->act($session, $action);
                }
                $snapshot = $observation['snapshot'] ?? $snapshot;
                $observeRevision($observation['snapshot'] ?? []);
                $assertion = $observation['assertion'] ?? [];
            } catch (RuntimeException $exception) {
                $assertActive();
                if ($exception->getMessage() === 'The deployment revision changed during guided QA.') {
                    throw $exception;
                }
            }
            $passed = $assertion['passed'] ?? null;
            $overflow = $assertion['horizontal_overflow_px'] ?? null;
            $results[] = [...$check, 'url' => $currentUrl, 'responsive_repair' => $assertion['responsive_repair'] ?? null, 'status' => match ($passed) {
                true => 'passed', false => 'failed', default => 'not_tested',
            }, 'observed' => match (true) {
                isset($assertion['summary']) => $assertion['summary'],
                is_int($overflow) => "At 375 px, the page extended {$overflow} px beyond its viewport.",
                $passed === true => 'The browser received a successful response and found visible content.',
                $passed === false => 'The browser did not receive a successful page with visible content.',
                default => 'The browser could not complete this direct check.',
            }];
            $progress($check['title'].'.', $observation);
        }

        return $results;
    }

    private function checkDateSort(string $session, array $snapshot, string $label): array
    {
        $control = collect($snapshot['elements'] ?? [])->first(fn (array $element): bool => ($element['tag'] ?? '') === 'button'
            && ! ($element['disabled'] ?? false) && ($element['type'] ?? '') !== 'submit' && $this->label($element) === $label);
        $before = $this->visibleDates($snapshot);
        if ($control === null || count(array_unique($before)) < 3) {
            return [];
        }
        $result = $this->browser->act($session, ['tool' => 'click', 'id' => $control['id']]);
        $after = $this->visibleDates($result['snapshot'] ?? []);
        $ascending = $before;
        sort($ascending, SORT_STRING);
        $actual = $after;
        sort($actual, SORT_STRING);
        if ($actual !== $ascending) {
            return [...$result, 'assertion' => []];
        }
        $passed = $after === $ascending || $after === array_reverse($ascending);

        return [...$result, 'assertion' => ['passed' => $passed, 'summary' => $passed
            ? 'The visible dates were in chronological order after sorting.'
            : 'The same dates were present after sorting, but they were in mixed calendar order.']];
    }

    /** @return list<string> */
    private function visibleDates(array $snapshot): array
    {
        $text = $snapshot['text'] ?? '';
        preg_match_all('~\b(?:20\d{2}-\d{2}-\d{2}|\d{1,2}/\d{1,2}/20\d{2})\b~', $text, $matches);
        $dates = [];
        $usesMonthFirst = preg_match('~\b(?:0?[1-9]|1[0-2])/(?:1[3-9]|2\d|3[01])/20\d{2}\b~', $text);
        foreach ($matches[0] as $date) {
            if (str_contains($date, '-')) {
                [$year, $month, $day] = array_map('intval', explode('-', $date));
            } elseif ($usesMonthFirst) {
                [$month, $day, $year] = array_map('intval', explode('/', $date));
            } else {
                continue;
            }
            if (checkdate($month, $day, $year)) {
                $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return $dates;
    }

    private static function actionInstruction(): string
    {
        return 'Execute one ordinary browser QA scenario. Return {actions:[...]} with up to max_actions_this_decision steps that can be chosen from the current observation. Bundle a checkpoint, known interaction, assertion and finish when possible. Choose one tool per step: click/fill/select with current id, press Enter or Tab, navigate to a known or visibly linked page, observe to refresh the page text, remember with checkpoint, assert_result with check and arguments, assert_layout for a 375 px measurement, finish_scenario, or not_tested. A click must be the first browser interaction in its batch. Place no further interactions after a click, keypress, or navigation in the same batch. After one of those actions you may still assert the observed result. Never invent references for future controls. Evidence comes from visible page text. Never treat the search input value as a result. Use remember before an operation if comparing two observations. Supported checks: visible or hidden (text), ordered (text then other), same_match (text appears before and after checkpoint), replaced (text before, other now, old text no longer present). For a case-variant search show the same intended result for both spellings using same_match. For date order put the earlier visible date first. For stale progress checkpoint the old progress and assert it changed immediately. Restore the disposable record if a visible undo exists. Finish after a browser assertion, including one that failed. Use not_tested for missing prerequisites. Never delete records, grant access, change settings or passwords, send messages, pay, test security, or fill account credentials.';
    }

    private function login(string $session, array $snapshot, array $credentials, callable $assertActive): array
    {
        $login = $this->loginControl($snapshot, ['button', 'input']);
        if ($login === null || $this->input($snapshot, 'password') === null) {
            $link = $this->loginControl($snapshot, ['a', 'button']);
            if ($link === null) {
                throw new RuntimeException('A supported sign-in form was not visible on the target.');
            }
            $snapshot = $this->browser->act($session, ['tool' => 'click', 'id' => $link['id']])['snapshot'];
        }
        foreach (['email', 'password'] as $kind) {
            if (! isset($credentials[$kind])) {
                continue;
            }
            $assertActive();
            $field = $this->input($snapshot, $kind);
            if ($field === null || $this->loginControl($snapshot, ['button', 'input']) === null) {
                throw new RuntimeException('A supported sign-in form was not visible on the target.');
            }
            $snapshot = $this->browser->act($session, ['tool' => 'fill', 'id' => $field['id'], 'value' => $credentials[$kind], 'sensitive' => true])['snapshot'];
        }
        foreach ($credentials['fields'] ?? [] as $custom) {
            $assertActive();
            $matches = collect($snapshot['elements'] ?? [])->filter(fn (array $element): bool => ! ($element['disabled'] ?? false)
                && in_array($element['tag'] ?? null, ['input', 'select'], true)
                && strcasecmp($this->label($element), $custom['label']) === 0);
            if ($matches->count() !== 1) {
                throw new RuntimeException('An additional sign-in field was missing or ambiguous. Use its exact visible label.');
            }
            $field = $matches->first();
            $snapshot = $this->browser->act($session, ['tool' => $field['tag'] === 'select' ? 'select' : 'fill',
                'id' => $field['id'], 'value' => $custom['value'], 'sensitive' => true])['snapshot'];
        }
        $assertActive();
        $submit = $this->loginControl($snapshot, ['button', 'input']);
        if ($submit === null) {
            throw new RuntimeException('A supported sign-in form was not visible on the target.');
        }
        $before = $snapshot['url'] ?? null;
        $response = $this->browser->act($session, ['tool' => 'click', 'id' => $submit['id']]);
        $snapshot = $response['snapshot'];
        $status = $snapshot['document_status'] ?? null;
        $text = $this->snapshotText($snapshot);
        $controls = implode(' ', array_map($this->label(...), $snapshot['elements'] ?? []));
        $signedInControl = preg_match('/\b(sign out|log out|logout|keluar)\b/i', $controls.' '.$text) === 1;
        $path = parse_url($snapshot['url'] ?? '', PHP_URL_PATH) ?: '';
        $dashboardPage = ($snapshot['url'] ?? null) !== $before && preg_match('~/(?:dashboard|workspace|portal|tasks)(?:/|$)~i', $path) === 1;
        $challenge = preg_match('/\b(?:two.factor authentication|verification code|security code|authenticator app|captcha|kode verifikasi)\b/i', $text) === 1;
        if ($this->input($snapshot, 'password') !== null || (! $signedInControl && ! $dashboardPage)
            || $challenge || is_int($status) && $status >= 400 || $text === '') {
            throw new RuntimeException('The target did not confirm sign-in. Check the disposable account and sign-in page.');
        }

        return $response;
    }

    private function loginControl(array $snapshot, array $tags): ?array
    {
        return collect($snapshot['elements'] ?? [])->first(fn (array $element): bool => in_array($element['tag'] ?? '', $tags, true)
            && ! ($element['disabled'] ?? false)
            && preg_match('/\A(?:sign[ -]?in|log[ -]?in|masuk)(?:\s+(?:to\b.*|ke\b.*))?\z/i', $this->label($element)) === 1);
    }

    private function input(array $snapshot, string $kind): ?array
    {
        return collect($snapshot['elements'] ?? [])->first(fn (array $element): bool => ($element['tag'] ?? '') === 'input'
            && ! ($element['disabled'] ?? false)
            && (($element['type'] ?? '') === $kind || ($kind === 'email' && ($element['type'] ?? '') === 'text'
                && preg_match('/\b(?:e[- ]?mail|username|nama pengguna)\b/i', $this->label($element)) === 1)));
    }

    private function label(array $element): string
    {
        return trim(($element['label'] ?? '') ?: ($element['text'] ?? ''));
    }

    private function browserAction(array $action, array $snapshot, array $visited, string $origin, bool $allowWrites): array
    {
        $tool = $action['tool'] ?? '';
        if ($tool === 'navigate') {
            $url = $action['url'] ?? null;
            $links = array_column($snapshot['elements'] ?? [], 'read_only_url');
            if (is_string($url) && (in_array($url, $visited, true) || in_array($url, $links, true)) && $this->targets->origin($url) === $origin && ! parse_url($url, PHP_URL_QUERY)) {
                return ['tool' => 'navigate', 'url' => $url];
            }
        } elseif ($tool === 'press' && in_array($action['key'] ?? null, ['Enter', 'Tab', 'Escape'], true)) {
            return ['tool' => 'press', 'key' => $action['key']];
        } elseif (in_array($tool, ['click', 'fill', 'select'], true)) {
            $element = collect($snapshot['elements'] ?? [])->firstWhere('id', $action['id'] ?? null);
            if (! is_array($element) || ($element['disabled'] ?? false)) {
                throw new RuntimeException('Use an enabled control in the current observation.');
            }
            $label = $this->label($element);
            $type = $element['type'] ?? '';
            if (preg_match('/\b(delete|remove|purge|destroy|invite|pay|purchase|checkout|buy|subscribe|sign out|log out|logout|password|security|settings|register|sign up|sign in|log in|reset)\b/i', $label)
                || (! $allowWrites && preg_match('/\b(complete|done|save|create|add|update|archive|send|toggle)\b/i', $label))) {
                throw new RuntimeException('The control is outside ordinary QA interactions.');
            }
            if ($tool === 'click' && ! in_array($type, ['file', 'hidden', 'password'], true)) {
                return ['tool' => 'click', 'id' => $element['id']];
            }
            $value = $action['value'] ?? null;
            if (is_string($value) && mb_strlen($value) <= 140 && ! str_contains($value, '[redacted]')) {
                if ($tool === 'select' && in_array($value, array_column($element['options'] ?? [], 'value'), true)) {
                    return ['tool' => 'select', 'id' => $element['id'], 'value' => $value];
                }
                if ($tool === 'fill' && in_array($element['tag'] ?? '', ['input', 'textarea'], true)
                    && in_array($type, ['', 'text', 'search', 'date', 'number'], true) && ! preg_match('/\b(e[- ]?mail|username|token|secret)\b/i', $label)) {
                    return ['tool' => 'fill', 'id' => $element['id'], 'value' => $value];
                }
            }
        }

        throw new RuntimeException('The requested step is unavailable in this browser session.');
    }

    private function assertResult(array $action, array $snapshot, array $checkpoints): array
    {
        $text = $action['text'] ?? '';
        $other = $action['other'] ?? '';
        $check = $action['check'] ?? '';
        $current = $this->snapshotText($snapshot);
        $before = $checkpoints[$action['checkpoint'] ?? ''] ?? null;
        if (! is_string($text) || trim($text) === '' || mb_strlen($text) > 140 || str_contains($text, '[redacted]')
            || ! is_string($other) || mb_strlen($other) > 140 || str_contains($other, '[redacted]') || $current === '') {
            return ['status' => 'not_tested', 'observed' => 'There was no usable visible text for this assertion.'];
        }
        $first = mb_strpos($current, $text);
        $second = $other === '' ? false : mb_strpos($current, $other);
        $wasPresent = $before !== null && mb_strpos($before, $text) !== false;
        $observed = match ($check) {
            'visible', 'hidden' => $first === false ? "“{$text}” was absent from the page." : "“{$text}” was visible on the page.",
            'ordered' => $first === false || $second === false ? 'One or both items were absent from the result.'
                : ($first < $second ? "“{$text}” appeared before “{$other}”." : "“{$other}” appeared before “{$text}”."),
            'same_match' => $first === false ? "“{$text}” appeared in the first observation and was absent from the second."
                : "“{$text}” appeared in both observations.",
            'replaced' => $first !== false ? "The page still displayed “{$text}” after the interaction."
                : ($second !== false ? "The page updated to “{$other}”." : "The expected replacement “{$other}” was not visible."),
            default => 'No supported assertion was recorded.',
        };
        $passed = match ($check) {
            'visible' => $first !== false,
            'hidden' => $first === false,
            'ordered' => $first !== false && $second !== false && $first < $second,
            'same_match' => $first !== false,
            'replaced' => $other !== '' && $text !== $other && $first === false && $second !== false,
            default => null,
        };
        if (in_array($check, ['same_match', 'replaced'], true) && ! $wasPresent || $check === 'ordered' && ($first === false || $second === false)
            || $check === 'replaced' && ($other === '' || $text === $other)) {
            return ['status' => 'not_tested', 'observed' => 'The comparison could not establish its starting value or both expected items.'];
        }

        return ['status' => match ($passed) {
            true => 'passed', false => 'failed', default => 'not_tested'
        }, 'observed' => $observed];
    }

    private function snapshotText(array $snapshot): string
    {
        return Str::squish(is_string($snapshot['text'] ?? null) ? $snapshot['text'] : '');
    }

    private function clean(mixed $value, array $secrets): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $entry) {
                if ($key === 'id' && is_string($entry) && preg_match('/\Ae\d+-\d+\z/', $entry)) {
                    continue;
                }
                $value[$key] = $this->clean($entry, $secrets);
            }

            return $value;
        }
        if (is_string($value) && $secrets !== []) {
            return GuidedRunInput::redact($value, $secrets);
        }

        return $value;
    }

    private function safeError(RuntimeException $exception, bool $duringSignIn): string
    {
        if ($duringSignIn) {
            if ($exception->getMessage() === 'An additional sign-in field was missing or ambiguous. Use its exact visible label.') {
                return $exception->getMessage();
            }

            return 'Sign-in was not confirmed. Check the disposable account and the site’s sign-in form.';
        }
        if ($exception->getMessage() === 'The deployment revision changed during guided QA.') {
            return 'The deployment revision changed. Rerun after the site is stable.';
        }

        return 'The browser or model could not complete this part of the run. Check the model connection and target availability.';
    }

    private function failureReason(RuntimeException $exception): string
    {
        $status = $exception->getCode();

        return match (true) {
            $status >= 400 && $status <= 599 => 'HTTP '.$status,
            str_starts_with($exception->getMessage(), 'The model returned invalid structured output') => 'invalid model JSON',
            str_starts_with($exception->getMessage(), 'The model response was incomplete') => 'incomplete model response',
            default => 'model or browser action unavailable',
        };
    }
}
