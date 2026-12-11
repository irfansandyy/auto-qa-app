<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

class GeminiModelPool
{
    public const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    private const MAX_OVERLOAD_RETRY_DELAY = 15;

    private const DAILY_RETRY_AFTER_THRESHOLD = 600;

    private const MAX_PARSED_RETRY_AFTER = 172_800;

    private ?GeminiPoolState $state = null;

    public function state(): GeminiPoolState
    {
        return $this->state ??= app(GeminiPoolState::class);
    }

    public function ready(): bool
    {
        return $this->keys() !== [] && $this->models() !== [];
    }

    public static function baseUrl(): string
    {
        $configured = trim((string) config('autoqa.gemini_base_url', ''));
        if ($configured === '' || filter_var($configured, FILTER_VALIDATE_URL) === false) {
            return self::BASE_URL;
        }
        $parts = parse_url($configured);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return self::BASE_URL;
        }

        return rtrim($configured, '/');
    }

    public static function proxyUrl(): ?string
    {
        $configured = trim((string) config('autoqa.gemini_proxy_url', ''));
        if ($configured === '' || filter_var($configured, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($configured);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']) ? $configured : null;
    }

    public function healthy(): bool
    {
        foreach ($this->keys() as $key) {
            try {
                if ($this->request($key, 3)->get(self::baseUrl().'/models', ['pageSize' => 1])->successful()) {
                    return true;
                }
            } catch (ConnectionException) {
            }
        }

        return false;
    }

    /** @param array<string, mixed> $payload */
    public function generate(array $payload, int $timeout, callable $inspect, ?callable $assertActive = null, ?string $stage = null): ?array
    {
        $state = $this->state();
        if ($state->isRegionUnavailable()) {
            return null;
        }
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        $keys = $this->keys();
        $models = $this->models();
        if ($keys === [] || $models === []) {
            return null;
        }

        foreach ($models as $position => $model) {
            if ($state->isModelCooledDown($model)) {
                continue;
            }
            $candidates = $state->orderedCandidatesForModel($model, $keys);
            foreach ($candidates as $candidate) {
                $slot = $candidate['slot'];
                $key = $candidate['key'];
                $keyFp = $candidate['fingerprint'];
                if ($state->isRegionUnavailable()) {
                    return null;
                }
                if ($state->isModelCooledDown($model)) {
                    break;
                }
                if ($state->isKeyInvalid($keyFp) || $state->isSlotDailyExhausted($model, $keyFp) || $state->isSlotCooledDown($model, $keyFp)) {
                    continue;
                }
                $waitMs = $state->plannedWaitMs($model, $keyFp);
                $remainingMs = (int) floor(($deadline - hrtime(true)) / 1_000_000);
                if ($remainingMs <= 0) {
                    return null;
                }
                if ($waitMs > 0) {
                    if ($waitMs > GeminiPoolState::MAX_PACE_WAIT_MS || ($waitMs + 1000) >= $remainingMs) {
                        continue;
                    }
                    if (! $this->sleepCalmly($waitMs, $deadline, $assertActive)) {
                        return null;
                    }
                    if ($state->isRegionUnavailable()) {
                        return null;
                    }
                    if ($state->isModelCooledDown($model)) {
                        break;
                    }
                    if ($state->isKeyInvalid($keyFp) || $state->isSlotDailyExhausted($model, $keyFp) || $state->isSlotCooledDown($model, $keyFp)) {
                        continue;
                    }
                }
                if (hrtime(true) >= $deadline) {
                    return null;
                }
                $attemptDeadline = $position < count($models) - 1
                    ? min($deadline, hrtime(true) + max(5, min(1200, intdiv($timeout, 2))) * 1_000_000_000)
                    : $deadline;
                $state->advanceCursor($keys, $slot);
                $state->recordDailyRequest($model, $keyFp);
                $started = hrtime(true);
                $clockStarted = $state->clock();
                $retriedConfiguration = false;
                try {
                    $request = $this->request($key, $this->remainingTimeout($attemptDeadline));
                    $response = $this->generateModel($request, $model, $payload, $attemptDeadline, retryOverload: true,
                        onRetry: function (Response $retried, int $attemptStarted) use ($inspect, $model, $slot, &$retriedConfiguration): void {
                            $retriedConfiguration = $retriedConfiguration || self::configurationIssue($retried) !== null;
                            $inspect($model, $slot + 1, $attemptStarted, $retried, null);
                        },
                        stage: $stage);
                } catch (ConnectionException $exception) {
                    $inspect($model, $slot + 1, $started, null, $exception);
                    $state->markModelCooldown($model, 15);

                    break;
                } finally {
                    $state->recordSlotTiming($model, $keyFp, $clockStarted, $state->clock());
                }
                $result = $inspect($model, $slot + 1, $started, $response, null);

                if (self::failedPrecondition($response) !== null) {
                    if (self::failedPrecondition($response) === 'region_unavailable') {
                        $state->markRegionUnavailable();

                        return null;
                    }
                    $state->markSlotDailyExhausted($model, $keyFp, 'failed_precondition');

                    continue;
                }

                $quotaIssue = self::quotaIssue($response);
                if ($quotaIssue !== null) {
                    $retryAfter = self::parsedRetryAfter($response);
                    if ($quotaIssue === 'daily_quota') {
                        $state->markSlotDailyExhausted($model, $keyFp, 'daily_quota', $retryAfter);
                    } else {
                        $state->markSlotCooldown($model, $keyFp, max(60, $retryAfter ?? 60));
                    }

                    continue;
                }
                if ($response->status() === 408 || $response->serverError()) {
                    $state->markModelCooldown($model, $this->retryDelay($response, 15));

                    break;
                }
                if ($response->status() === 401 || $this->hasInvalidKeyReason($response)) {
                    $state->markKeyInvalid($keyFp);

                    continue;
                }
                if (in_array($response->status(), [403, 404], true)) {
                    $state->markSlotDailyExhausted($model, $keyFp, 'model_unavailable');

                    continue;
                }
                if ($retriedConfiguration && self::configurationIssue($response) !== null) {
                    break;
                }
                if (! $response->successful()) {
                    throw new RuntimeException('Model request failed. Check the configured model name and JSON output support.', $response->status());
                }

                if ($result === null) {
                    $state->markModelCooldown($model, 15);

                    break;
                }

                return $result;
            }
        }

        return null;
    }

    public function containsCredential(string $content): bool
    {
        $proxyPassword = self::proxyUrl() ? parse_url((string) self::proxyUrl(), PHP_URL_PASS) : null;
        if (is_string($proxyPassword) && $proxyPassword !== '' && str_contains($content, $proxyPassword)) {
            return true;
        }

        return array_any($this->keys(), fn (string $key): bool => str_contains($content, $key));
    }

    /** @param array<string, mixed> $payload */
    public function generateModel(#[\SensitiveParameter] PendingRequest $request, string $model, array $payload, int $deadline, bool $retryOverload = false, ?\Closure $onRetry = null, ?string $stage = null): Response
    {
        $url = self::baseUrl().'/models/'.rawurlencode($model).':generateContent';
        $payload = $this->withModelThinking($model, $payload, $stage);
        $changed = [];
        while (true) {
            $started = hrtime(true);
            $response = $request->timeout($this->remainingTimeout($deadline))->post($url, $payload);
            $issue = self::configurationIssue($response);
            $maxChanges = in_array($issue, ['thinking_configuration', 'output_token_limit'], true) ? 2 : 1;
            if ($issue !== null && ($changed[$issue] ?? 0) < $maxChanges && $this->adjustConfiguration($payload, $issue)) {
                $changed[$issue] = ($changed[$issue] ?? 0) + 1;
                $onRetry?->__invoke($response, $started);

                continue;
            }
            if ($retryOverload && $response->status() === 503) {
                $delay = $this->retryDelay($response, 1);
                if ($delay <= self::MAX_OVERLOAD_RETRY_DELAY && $this->remainingTimeout($deadline) > $delay) {
                    $retryOverload = false;
                    $onRetry?->__invoke($response, $started);
                    Sleep::for($delay)->seconds();

                    continue;
                }
            }

            return $response;
        }
    }

    public function maxOutputTokensFor(string $model, ?string $stage = null): int
    {
        if ($stage === 'browser_tool_turn') {
            return (str_contains($model, 'flash-lite') || str_starts_with($model, 'gemma-')) ? 8_192 : 16_384;
        }

        return match (true) {
            preg_match('/\Agemini-(?:4-|3[.-]|2\.5-)/', $model) === 1 => 65_536,
            str_starts_with($model, 'gemma-4-') => 32_768,
            default => 16_384,
        };
    }

    /** @return array{thinkingLevel: string}|array{thinkingBudget: int}|null */
    public function toolThinking(string $model, ?string $stage = null): ?array
    {
        $thinking = $this->withModelThinking($model, [], $stage)['generationConfig']['thinkingConfig'] ?? null;
        if (isset($thinking['thinkingLevel'])) {
            $thinking['thinkingLevel'] = strtoupper((string) $thinking['thinkingLevel']);
        }

        return $thinking;
    }

    /** @return array{thinkingLevel: string}|array{thinkingBudget: int}|null */
    public function steppedDownToolThinking(string $model): ?array
    {
        return match (true) {
            preg_match('/\Agemini-(?:4-|3[.-])/', $model) === 1 || str_starts_with($model, 'gemma-4-') => ['thinkingLevel' => 'LOW'],
            preg_match('/\Agemini-2\.5-/', $model) === 1 => ['thinkingBudget' => 1_024],
            default => null,
        };
    }

    /** @param array<string, mixed> $payload */
    private function withModelThinking(string $model, array $payload, ?string $stage = null): array
    {
        if ($stage === 'browser_tool_turn') {
            $configured = strtolower(trim((string) config('autoqa.browser_thinking_level', 'medium')));
            $level = in_array($configured, ['minimal', 'low', 'medium', 'high'], true) ? $configured : 'medium';

            $thinking = match (true) {
                preg_match('/\Agemini-(?:4-|3[.-])/', $model) === 1 || str_starts_with($model, 'gemma-4-') => ['thinkingLevel' => $level],
                preg_match('/\Agemini-2\.5-/', $model) === 1 => ['thinkingBudget' => 4_096],
                default => null,
            };
        } elseif ($stage === 'master_browser_plan') {
            $thinking = match (true) {
                preg_match('/\Agemini-(?:4-|3[.-])/', $model) === 1 || str_starts_with($model, 'gemma-4-') => ['thinkingLevel' => 'high'],
                preg_match('/\Agemini-2\.5-flash(?:[.-]|\z)/', $model) === 1 => ['thinkingBudget' => 24_576],
                preg_match('/\Agemini-2\.5-pro(?:[.-]|\z)/', $model) === 1 => ['thinkingBudget' => 32_768],
                default => null,
            };
        } else {
            $thinking = match (true) {
                preg_match('/\Agemini-4-(?:hydrogen|neon)(?:[.-]|\z)/', $model) === 1 => ['thinkingLevel' => 'xhigh'],
                preg_match('/\Agemini-(?:3[.-]|4-(?:argon|carbon)(?:[.-]|\z))/', $model) === 1 => ['thinkingLevel' => 'high'],
                str_starts_with($model, 'gemma-4-') => ['thinkingLevel' => 'high'],
                preg_match('/\Agemini-2\.5-flash(?:[.-]|\z)/', $model) === 1 => ['thinkingBudget' => 24_576],
                preg_match('/\Agemini-2\.5-pro(?:[.-]|\z)/', $model) === 1 => ['thinkingBudget' => 32_768],
                default => null,
            };
        }
        if ($thinking !== null) {
            $payload['generationConfig']['thinkingConfig'] = $thinking;
        }
        $payload['generationConfig']['maxOutputTokens'] = $this->maxOutputTokensFor($model, $stage);

        return $payload;
    }

    public static function configurationIssue(Response $response): ?string
    {
        if ($response->status() !== 400) {
            return null;
        }
        $message = $response->json('error.message', '');
        $message = is_string($message) ? $message : '';

        return match (true) {
            preg_match('/response[_\s.-]*(?:json[_\s.-]*)?schema|structured output/i', $message) === 1 => 'response_schema',
            preg_match('/thinking[\s_.-]*(?:level|budget|config)/i', $message) === 1 => 'thinking_configuration',
            preg_match('/max[_\s.-]*output[_\s.-]*tokens|output token limit/i', $message) === 1 => 'output_token_limit',
            default => null,
        };
    }

    public static function failedPrecondition(Response $response): ?string
    {
        if ($response->status() !== 400 || $response->json('error.status') !== 'FAILED_PRECONDITION') {
            return null;
        }
        $message = $response->json('error.message');

        return is_string($message) && preg_match('/(?:user location|country|region).{0,100}(?:not supported|not available|unsupported)/i', $message) === 1
            ? 'region_unavailable' : 'failed_precondition';
    }

    public static function quotaIssue(Response $response): ?string
    {
        if ($response->status() !== 429 && $response->json('error.status') !== 'RESOURCE_EXHAUSTED') {
            return null;
        }

        $details = (array) $response->json('error.details', []);
        foreach ($details as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            $violations = is_array($detail['violations'] ?? null) ? $detail['violations'] : [];
            foreach ($violations as $violation) {
                if (! is_array($violation)) {
                    continue;
                }
                $quotaValue = $violation['quotaValue'] ?? null;
                if ($quotaValue === '0' || $quotaValue === 0) {
                    return 'daily_quota';
                }
                $identifier = trim((string) ($violation['quotaId'] ?? '').' '.(string) ($violation['quotaMetric'] ?? ''));
                if ($identifier !== '' && preg_match('/PerDay|RequestsPerDay|GenerateRequestsPerDay|TokensPerDay/i', $identifier) === 1) {
                    return 'daily_quota';
                }
            }
        }

        $message = $response->json('error.message');
        if (is_string($message) && preg_match('/\b(?:per\s*day|daily|requests?\s*per\s*day|rpd)\b|limit:\s*0\b/i', $message) === 1) {
            return 'daily_quota';
        }

        $retryAfter = self::parsedRetryAfter($response);
        if ($retryAfter !== null && $retryAfter > self::DAILY_RETRY_AFTER_THRESHOLD) {
            return 'daily_quota';
        }

        return 'rate_limit';
    }

    public static function parsedRetryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');
        $date = $header && ! ctype_digit($header) ? strtotime($header) : false;
        $delay = $date !== false ? $date - now()->timestamp : (float) (int) $header;
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            $retry = $detail['retryDelay'] ?? null;
            if (is_string($retry) && preg_match('/\A(\d+(?:\.\d+)?)s\z/', $retry, $matches) === 1) {
                $delay = max($delay, (float) $matches[1]);
            }
        }

        return $delay > 0 ? (int) ceil(min(self::MAX_PARSED_RETRY_AFTER, $delay)) : null;
    }

    private function adjustConfiguration(array &$payload, string $issue): bool
    {
        $config = &$payload['generationConfig'];
        if ($issue === 'response_schema' && isset($config['responseJsonSchema'])) {
            $payload['systemInstruction']['parts'][] = ['text' => 'Use this JSON schema for the response: '.json_encode($config['responseJsonSchema'], JSON_THROW_ON_ERROR)];
            unset($config['responseJsonSchema']);

            return true;
        }
        if ($issue === 'thinking_configuration' && isset($config['thinkingConfig'])) {
            $level = $config['thinkingConfig']['thinkingLevel'] ?? null;
            if (is_string($level) && strtolower($level) === 'xhigh') {
                $config['thinkingConfig']['thinkingLevel'] = 'high';
            } else {
                unset($config['thinkingConfig']);
            }

            return true;
        }
        if ($issue === 'output_token_limit') {
            $current = (int) ($config['maxOutputTokens'] ?? 0);
            $stepped = match (true) {
                $current > 32_768 => 32_768,
                $current > 16_384 => 16_384,
                $current > 8_192 => 8_192,
                default => null,
            };
            if ($stepped !== null) {
                $config['maxOutputTokens'] = $stepped;

                return true;
            }
        }

        return false;
    }

    private function sleepCalmly(int $waitMs, int $deadline, ?callable $assertActive): bool
    {
        $remaining = $waitMs;
        while ($remaining > 0) {
            if ($assertActive !== null) {
                $assertActive();
            }
            if (hrtime(true) >= $deadline) {
                return false;
            }
            $chunk = min(250, $remaining);
            Sleep::for($chunk)->milliseconds();
            $remaining -= $chunk;
        }
        if ($assertActive !== null) {
            $assertActive();
        }

        return hrtime(true) < $deadline;
    }

    private function remainingTimeout(int $deadline): int
    {
        $remaining = (int) ceil(($deadline - hrtime(true)) / 1_000_000_000);
        if ($remaining <= 0) {
            throw new ConnectionException('Model request deadline reached.');
        }

        return $remaining;
    }

    private function request(#[\SensitiveParameter] string $key, int $timeout): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(min(10, $timeout))->timeout($timeout)
            ->withHeaders(['x-goog-api-key' => $key]);
        if ($proxy = self::proxyUrl()) {
            $request = $request->withOptions(['proxy' => $proxy]);
        }

        return $request;
    }

    private function hasInvalidKeyReason(Response $response): bool
    {
        if (! in_array($response->status(), [400, 403], true)) {
            return false;
        }
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && in_array($detail['reason'] ?? null, ['API_KEY_INVALID', 'API_KEY_SERVICE_BLOCKED', 'API_KEY_REVOKED'], true)) {
                return true;
            }
        }

        return false;
    }

    private function retryDelay(Response $response, int $default = 60): int
    {
        return self::parsedRetryAfter($response) ?? $default;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return $this->configuredStrings('autoqa.gemini_api_keys', '/\A[^\x00-\x20\x7f]+\z/');
    }

    /** @return list<string> */
    public function models(): array
    {
        return $this->configuredStrings('autoqa.gemini_models', '/\A(?:gemini|gemma)-[a-z0-9][a-z0-9.-]{0,100}\z/');
    }

    /** @return list<string> */
    private function configuredStrings(string $config, string $pattern): array
    {
        $values = array_map(fn ($value): string => is_string($value) ? trim($value) : '', (array) config($config, []));

        return array_values(array_unique(array_filter($values, fn (string $value): bool => preg_match($pattern, $value) === 1)));
    }
}
