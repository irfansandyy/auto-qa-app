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

    private const MAX_OVERLOAD_RETRY_DELAY = 3;

    /** @var array<int, array<string, int>> */
    private array $retryAt = [];

    /** @var array<string, int> */
    private array $modelRetryAt = [];

    /** @var array<int, true> */
    private array $invalidKeys = [];

    private bool $regionUnavailable = false;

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
    public function generate(array $payload, int $timeout, callable $inspect): ?array
    {
        if ($this->regionUnavailable) {
            return null;
        }
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        $keys = $this->keys();
        $models = $this->models();
        foreach ($models as $position => $model) {
            if (($this->modelRetryAt[$model] ?? 0) > now()->timestamp) {
                continue;
            }
            foreach ($keys as $index => $key) {
                if (isset($this->invalidKeys[$index]) || ($this->retryAt[$index][$model] ?? 0) > now()->timestamp) {
                    continue;
                }
                if (hrtime(true) >= $deadline) {
                    return null;
                }
                $attemptDeadline = $position < count($models) - 1
                    ? min($deadline, hrtime(true) + max(5, min(1200, intdiv($timeout, 2))) * 1_000_000_000)
                    : $deadline;
                $started = hrtime(true);
                $retriedConfiguration = false;
                try {
                    $request = $this->request($key, $this->remainingTimeout($attemptDeadline));
                    $response = $this->generateModel($request, $model, $payload, $attemptDeadline, retryOverload: true,
                        onRetry: function (Response $retried, int $attemptStarted) use ($inspect, $model, $index, &$retriedConfiguration): void {
                            $retriedConfiguration = $retriedConfiguration || self::configurationIssue($retried) !== null;
                            $inspect($model, $index + 1, $attemptStarted, $retried, null);
                        });
                } catch (ConnectionException $exception) {
                    $inspect($model, $index + 1, $started, null, $exception);
                    $this->modelRetryAt[$model] = now()->timestamp + 15;

                    break;
                }
                $result = $inspect($model, $index + 1, $started, $response, null);

                if (self::failedPrecondition($response) !== null) {
                    if (self::failedPrecondition($response) === 'region_unavailable') {
                        $this->regionUnavailable = true;

                        return null;
                    }
                    $this->retryAt[$index][$model] = PHP_INT_MAX;

                    continue;
                }

                if ($response->status() === 429 || $response->json('error.status') === 'RESOURCE_EXHAUSTED') {
                    $this->retryAt[$index][$model] = now()->timestamp + $this->retryDelay($response);

                    continue;
                }
                if ($response->status() === 408 || $response->serverError()) {
                    $this->modelRetryAt[$model] = now()->timestamp + $this->retryDelay($response);

                    break;
                }
                if ($response->status() === 401 || $this->hasInvalidKeyReason($response)) {
                    $this->invalidKeys[$index] = true;

                    continue;
                }
                if (in_array($response->status(), [403, 404], true)) {
                    $this->retryAt[$index][$model] = PHP_INT_MAX;

                    continue;
                }
                if ($retriedConfiguration && self::configurationIssue($response) !== null) {
                    break;
                }
                if (! $response->successful()) {
                    throw new RuntimeException('Model request failed. Check the configured model name and JSON output support.', $response->status());
                }

                if ($result === null) {
                    $this->modelRetryAt[$model] = now()->timestamp + 15;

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
    public function generateModel(#[\SensitiveParameter] PendingRequest $request, string $model, array $payload, int $deadline, bool $retryOverload = false, ?\Closure $onRetry = null): Response
    {
        $url = self::baseUrl().'/models/'.rawurlencode($model).':generateContent';
        $payload = $this->withModelThinking($model, $payload);
        $changed = [];
        while (true) {
            $started = hrtime(true);
            $response = $request->timeout($this->remainingTimeout($deadline))->post($url, $payload);
            $issue = self::configurationIssue($response);
            if ($issue !== null && ! isset($changed[$issue]) && $this->adjustConfiguration($payload, $issue)) {
                $changed[$issue] = true;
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

    /** @return array{thinkingLevel: string}|array{thinkingBudget: int}|null */
    public function toolThinking(string $model): ?array
    {
        $thinking = $this->withModelThinking($model, [])['generationConfig']['thinkingConfig'] ?? null;
        if (isset($thinking['thinkingLevel'])) {
            $thinking['thinkingLevel'] = preg_match('/\Agemini-(?:4-hydrogen|4-neon|3\.8-flash)(?:[.-]|\z)/', $model)
                ? 'MEDIUM'
                : strtoupper($thinking['thinkingLevel']);
        }

        return $thinking;
    }

    /** @param array<string, mixed> $payload */
    private function withModelThinking(string $model, array $payload): array
    {
        [$thinking, $outputTokens] = match (true) {
            preg_match('/\Agemini-4-(?:hydrogen|neon)(?:[.-]|\z)/', $model) === 1 => [['thinkingLevel' => 'xhigh'], 65_536],
            preg_match('/\Agemini-(?:3[.-]|4-(?:argon|carbon)(?:[.-]|\z))/', $model) === 1 => [['thinkingLevel' => 'high'], 65_536],
            str_starts_with($model, 'gemma-4-') => [['thinkingLevel' => 'high'], 32_768],
            preg_match('/\Agemini-2\.5-flash(?:[.-]|\z)/', $model) === 1 => [['thinkingBudget' => 24_576], 32_768],
            preg_match('/\Agemini-2\.5-pro(?:[.-]|\z)/', $model) === 1 => [['thinkingBudget' => 32_768], 40_960],
            default => [null, null],
        };
        if ($thinking !== null) {
            $schema = $payload['generationConfig']['responseJsonSchema'] ?? null;
            if ($schema === QaDecisionSchemas::sourceSelection()) {
                $thinking = isset($thinking['thinkingLevel']) ? ['thinkingLevel' => 'low'] : ['thinkingBudget' => 1024];
            }
            $payload['generationConfig']['thinkingConfig'] = $thinking;
            $payload['generationConfig']['maxOutputTokens'] = $outputTokens;
        }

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
            if (in_array($level, ['xhigh', 'low'], true)) {
                $config['thinkingConfig']['thinkingLevel'] = 'high';
            } else {
                unset($config['thinkingConfig']);
            }

            return true;
        }
        if ($issue === 'output_token_limit' && ($config['maxOutputTokens'] ?? 0) > 6144) {
            $config['maxOutputTokens'] = 6144;
            unset($config['thinkingConfig']);

            return true;
        }

        return false;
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
        foreach ((array) $response->json('error.details') as $detail) {
            if (in_array($detail['reason'] ?? null, ['API_KEY_INVALID', 'API_KEY_SERVICE_BLOCKED', 'API_KEY_REVOKED'], true)) {
                return true;
            }
        }

        return false;
    }

    private function retryDelay(Response $response, int $default = 60): int
    {
        $header = $response->header('Retry-After');
        $date = $header && ! ctype_digit($header) ? strtotime($header) : false;
        $delay = $date !== false ? $date - now()->timestamp : (int) $header;
        foreach ((array) $response->json('error.details') as $detail) {
            $retry = $detail['retryDelay'] ?? null;
            if (is_string($retry) && preg_match('/\A(\d+(?:\.\d+)?)s\z/', $retry, $matches) === 1) {
                $delay = max($delay, (float) $matches[1]);
            }
        }

        return $delay > 0 ? (int) ceil(min(86400, $delay)) : $default;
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
