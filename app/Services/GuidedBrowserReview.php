<?php

namespace App\Services;

use App\Models\QaRun;
use Illuminate\Support\Str;
use RuntimeException;

class GuidedBrowserReview
{
    public function __construct(
        private BrowserWorker $browser,
        private ModelClient $models,
        private TargetPolicy $targets,
        private QaRuleCatalog $catalog,
    ) {}

    public function review(QaRun $run, callable $assertActive, callable $progress): array
    {
        $credentials = $run->target_credentials ?? [];
        $secrets = array_values(array_filter($credentials, 'is_string'));
        $extended = $run->review_depth === 'extended';
        $limit = $extended ? 120 : 36;
        $deadline = microtime(true) + ($extended ? 780 : 240);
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
        $exhausted = false;

        try {
            $assertActive();
            $state = $this->browser->startGuided($run->project->website_url, $run->project->target_mode, $run->allow_test_writes ?? false);
            $session = $state['session_id'];
            $snapshot = $state['snapshot'];
            $sourceSha = $snapshot['source_sha'] ?? null;
            if ($credentials !== []) {
                $snapshot = $this->login($session, $snapshot, $credentials, $assertActive);
                $observed = $snapshot['source_sha'] ?? null;
                if (is_string($observed) && is_string($sourceSha) && $observed !== $sourceSha) {
                    $sourceConflict = true;
                    throw new RuntimeException('The deployment revision changed during guided QA.');
                }
                $sourceSha ??= $observed;
                $scenarios[] = ['title' => 'Sign in with the test account', 'status' => 'passed',
                    'sector' => 'ux', 'expected' => 'The test account reaches a signed-in page.',
                    'observed' => 'The sign-in form closed and the site displayed a signed-in page.'];
                $progress('Signed in with the test account.');
            }

            $model = $this->models->forUser($run->project->user);
            $publicPage = $this->clean($snapshot, $secrets);
            $plan = $model->decide(
                'Plan ordinary browser QA scenarios. Return one object with scenarios, up to the supplied limit. Make each explicitly requested behavior a separate scenario, in the requested order. If guidance describes a known bug, infer the intended working behavior and test it. Use selected rule references for ordinary functional, responsive and accessible interaction checks applicable to the page. No security testing, access-control tests, account changes, outbound messages, purchases, or deleting data. Design a restoration step for any explicitly authorized disposable test record change. Do not claim you tested anything during planning.',
                ['scenario_limit' => $scenarioLimit, 'guidance' => $guidance, 'page' => $publicPage,
                    'sectors' => $checks, 'rule_references' => $rules, 'test_record_changes_allowed' => $run->allow_test_writes ?? false],
                $extended ? 60 : 40, QaDecisionSchemas::guidedPlan(),
            );
            $assertActive();
            $planned = [];
            foreach (array_slice(is_array($plan['scenarios'] ?? null) ? $plan['scenarios'] : [], 0, $scenarioLimit) as $item) {
                if (is_array($item) && is_string($item['title'] ?? null) && is_string($item['expected'] ?? null)
                    && in_array($item['sector'] ?? null, $checks, true) && filled($item['title']) && filled($item['expected'])) {
                    $planned[] = ['title' => Str::limit($this->clean($item['title'], $secrets), 140),
                        'expected' => Str::limit($this->clean($item['expected'], $secrets), 320), 'sector' => $item['sector']];
                }
            }
            if ($planned === []) {
                throw new RuntimeException('The model did not return an executable scenario for the selected QA areas.');
            }

            $origin = $this->targets->origin($run->project->website_url);
            $visited = [];
            foreach ($planned as $scenario) {
                $result = null;
                $history = [];
                $checkpoints = [];
                $pending = null;
                $visited[] = $snapshot['url'] ?? '';
                $cursor = count($scenarios);
                $perScenario = $extended ? 18 : 12;
                for ($index = 0; $index < $perScenario && $steps < $limit && microtime(true) < $deadline; $index++) {
                    $assertActive();
                    $steps++;
                    try {
                        $action = $model->decide(self::actionInstruction(), [
                            'scenario' => $scenario, 'page' => $this->clean($snapshot, $secrets),
                            'history' => array_slice($history, -7), 'checkpoints' => array_keys($checkpoints),
                            'previous_result' => $pending,
                            'known_pages' => array_values(array_unique(array_slice($visited, -8))),
                            'test_record_changes_allowed' => $run->allow_test_writes ?? false,
                            'steps_remaining' => min($limit - $steps, $perScenario - $index - 1),
                        ], min(35, max(1, (int) ($deadline - microtime(true)))), QaDecisionSchemas::guidedAction());
                        $action = $this->clean($action, $secrets);
                        $assertActive();
                        $tool = $action['tool'] ?? '';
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
                                    'observed' => "At 375 px, the page extended {$overflow} px beyond its viewport."];
                            }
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
                            $observation = $this->browser->act($session, $operation);
                            $snapshot = $observation['snapshot'] ?? $snapshot;
                            $visited[] = $snapshot['url'] ?? '';
                            $label = $operation['tool'] === 'navigate' ? 'a previously observed page' : ($operation['tool'].' on a visible control');
                            $history[] = 'Performed '.$label.'.';
                        }
                        $observed = $snapshot['source_sha'] ?? null;
                        if (is_string($observed) && is_string($sourceSha) && $observed !== $sourceSha) {
                            $sourceConflict = true;
                            throw new RuntimeException('The deployment revision changed during guided QA.');
                        }
                        $sourceSha ??= $observed;
                    } catch (RuntimeException $exception) {
                        if ($exception->getMessage() === 'The deployment revision changed during guided QA.') {
                            throw $exception;
                        }
                        $history[] = 'The last step could not run. Use the latest visible controls and a supported assertion.';
                    }
                }
                $assertActive();
                $exhausted = $exhausted || $steps >= $limit || microtime(true) >= $deadline || $result === null;
                $scenarios[$cursor] = [...$scenario, ...($result ?? $pending ?? ['status' => 'not_tested',
                    'observed' => 'The run reached its scenario limit before this behavior could be verified.'])];
                $progress($scenarios[$cursor]['title'].' — '.$scenarios[$cursor]['status'].'.');
            }
        } catch (RuntimeException $exception) {
            $assertActive();
            $scenarios[] = ['title' => $credentials !== [] && $scenarios === [] ? 'Sign in with the test account' : 'Guided browser review',
                'sector' => 'ux', 'status' => 'not_tested', 'expected' => 'Reach the requested page and execute a browser assertion.',
                'observed' => $this->safeError($exception, $credentials !== [] && $scenarios === [])];
        } finally {
            if (is_string($session)) {
                try {
                    $this->browser->close($session);
                } catch (RuntimeException) {
                    // Guided sessions contain no downloadable evidence and expire on the worker.
                }
            }
        }

        return ['scenarios' => $scenarios, 'source_sha' => $sourceSha, 'source_conflict' => $sourceConflict, 'budget' => [
            'steps' => $steps, 'limit' => $limit, 'exhausted' => $exhausted, 'rules_considered' => count($rules),
        ]];
    }

    private static function actionInstruction(): string
    {
        return 'Execute one ordinary browser QA scenario. Choose exactly one tool per step: click/fill/select with current id, press Enter or Tab, navigate to a known or visibly linked page, observe to refresh the current page text, remember with checkpoint, assert_result with check and arguments, assert_layout for an actual 375 px measurement, finish_scenario, or not_tested. Evidence comes from visible page text. Never treat the search input value as a result. Use remember before an operation if comparing two observations. Supported checks: visible or hidden (text), ordered (text then other), same_match (text appears before and after checkpoint), replaced (text before, other now, old text no longer present). For a case-variant search show the same intended result for both spellings using same_match. For date order put the earlier visible date first. For stale progress checkpoint the old progress and assert it changed immediately; then restore the disposable record if a visible undo exists. Finish after a browser assertion, including an assertion that failed. Use not_tested for missing prerequisites. Never delete records, grant access, change settings or passwords, send messages, pay, test security, or fill account credentials.';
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
            $assertActive();
            $field = $this->input($snapshot, $kind);
            if ($field === null || $this->loginControl($snapshot, ['button', 'input']) === null) {
                throw new RuntimeException('A supported sign-in form was not visible on the target.');
            }
            $snapshot = $this->browser->act($session, ['tool' => 'fill', 'id' => $field['id'], 'value' => $credentials[$kind], 'sensitive' => true])['snapshot'];
        }
        $assertActive();
        $submit = $this->loginControl($snapshot, ['button', 'input']);
        if ($submit === null) {
            throw new RuntimeException('A supported sign-in form was not visible on the target.');
        }
        $before = $snapshot['url'] ?? null;
        $snapshot = $this->browser->act($session, ['tool' => 'click', 'id' => $submit['id']])['snapshot'];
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

        return $snapshot;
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
            return array_map(fn (mixed $entry): mixed => $this->clean($entry, $secrets), $value);
        }
        if (is_string($value) && $secrets !== []) {
            return str_ireplace([...$secrets, ...array_map('rawurlencode', $secrets), ...array_map('htmlspecialchars', $secrets)], '[redacted]', $value);
        }

        return $value;
    }

    private function safeError(RuntimeException $exception, bool $duringSignIn): string
    {
        if ($duringSignIn) {
            return 'Sign-in was not confirmed. Check the disposable account and the site’s sign-in form.';
        }
        if ($exception->getMessage() === 'The deployment revision changed during guided QA.') {
            return 'The deployment revision changed. Rerun after the site is stable.';
        }

        return 'The browser or model could not complete this part of the run. Check the model connection and target availability.';
    }
}
