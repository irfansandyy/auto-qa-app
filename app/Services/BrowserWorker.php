<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class BrowserWorker
{
    public function ready(): bool
    {
        $token = (string) config('autoqa.browser_worker_token', config('autoqa.browser_token', ''));
        $url = (string) config('autoqa.browser_worker_url', config('autoqa.browser_url', ''));

        return strlen($token) >= 24 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    public function health(): array
    {
        try {
            return $this->request('GET', '/health');
        } catch (RuntimeException $exception) {
            return ['status' => 'unavailable', 'ready' => false, 'message' => $exception->getMessage()];
        }
    }

    public function start(string $url, string $mode = 'public', bool $readOnly = false): array
    {
        return $this->request('POST', '/sessions', ['url' => $url, 'mode' => $mode, ...($readOnly ? ['read_only' => true] : [])]);
    }

    public function startGuided(string $url, string $mode, bool $allowTestWrites = false): array
    {
        return $this->request('POST', '/sessions', ['url' => $url, 'mode' => $mode, 'profile' => 'guided', 'allow_test_writes' => $allowTestWrites]);
    }

    public function snapshot(string $sessionId): array
    {
        $result = $this->request('GET', $this->sessionPath($sessionId));

        return $result['snapshot'] ?? [];
    }

    public function act(string $sessionId, array $action): array
    {
        return $this->request('POST', $this->sessionPath($sessionId).'/action', $action);
    }

    public function guidedEvents(string $sessionId): array
    {
        return $this->act($sessionId, ['tool' => 'collect_events'])['passive_errors'] ?? [];
    }

    public function screenshot(string $sessionId): array
    {
        return $this->act($sessionId, ['tool' => 'screenshot']);
    }

    public function close(string $sessionId): array
    {
        return $this->request('DELETE', $this->sessionPath($sessionId));
    }

    public function geminiTurn(#[\SensitiveParameter] array $payload, int $timeout, ?callable $onEvent = null, ?callable $assertActive = null): array
    {
        if ($onEvent === null) {
            return $this->request('POST', '/internal/gemini-turn', $payload, $timeout + 15);
        }

        $idleTimeout = is_int($payload['idle_timeout'] ?? null) ? $payload['idle_timeout'] : min($timeout, 1200);
        $readTimeout = min($timeout + 15, max(30, $idleTimeout + 15));
        $response = $this->sendWorkerRequest(
            'POST',
            '/internal/gemini-turn',
            $payload,
            $timeout + 15,
            ['stream' => true, 'read_timeout' => $readTimeout],
            ['Accept' => 'application/x-ndjson, application/json'],
        );

        if (! str_contains(strtolower((string) $response->header('Content-Type')), 'application/x-ndjson')) {
            return $this->validateResult($response->json());
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $turn = null;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(8192);
                if ($chunk === '') {
                    continue;
                }
                $buffer .= $chunk;
                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $newline));
                    $buffer = substr($buffer, $newline + 1);
                    if ($line === '') {
                        continue;
                    }
                    $turn = $this->consumeNdjsonLine($line, $onEvent, $assertActive) ?? $turn;
                }
            }
            if (trim($buffer) !== '') {
                $turn = $this->consumeNdjsonLine(trim($buffer), $onEvent, $assertActive) ?? $turn;
            }
        } catch (ConnectionException $exception) {
            if (Context::has('diagnostic_id')) {
                RunDiagnostics::write('browser_request', 'connection_failed');
            }
            throw new RuntimeException('The private browser worker is unavailable. Start it and check BROWSER_WORKER_URL.', previous: $exception);
        } finally {
            $body->close();
        }

        return $this->validateResult($turn);
    }

    private function sessionPath(string $sessionId): string
    {
        if (! preg_match('/\A[a-zA-Z0-9-]{1,80}\z/', $sessionId)) {
            throw new RuntimeException('Invalid browser session reference.');
        }

        return '/sessions/'.$sessionId;
    }

    private function request(string $method, string $path, #[\SensitiveParameter] array $data = [], ?int $timeout = null): array
    {
        $response = $this->sendWorkerRequest($method, $path, $data, $timeout);

        return $this->validateResult($response->json());
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, string>  $headers
     */
    private function sendWorkerRequest(
        string $method,
        string $path,
        #[\SensitiveParameter] array $data = [],
        ?int $timeout = null,
        array $options = [],
        array $headers = [],
    ): Response {
        $token = (string) config('autoqa.browser_worker_token', config('autoqa.browser_token', ''));
        if (strlen($token) < 24) {
            throw new RuntimeException('Configure BROWSER_WORKER_TOKEN with at least 24 characters before running browser QA.');
        }

        $baseUrl = rtrim((string) config('autoqa.browser_worker_url', config('autoqa.browser_url', 'http://127.0.0.1:3001')), '/');

        try {
            /** @var PendingRequest $pending */
            $pending = Http::acceptJson()
                ->asJson()
                ->withOptions(['proxy' => '', ...$options])
                ->withToken($token)
                ->withHeaders(array_filter([
                    'X-Trace-Diagnostic' => Context::get('diagnostic_id'),
                    'X-Trace-Run' => Context::get('run_id'),
                    'X-Trace-Run-Number' => Context::get('run_number'),
                    'X-Trace-Project' => Context::get('project_slug'),
                    'X-Trace-Attempt' => Context::get('attempt'),
                    ...$headers,
                ], fn ($value): bool => $value !== null))
                ->connectTimeout(3)
                ->withoutRedirecting()
                ->timeout($timeout ?? (int) config('autoqa.browser_worker_timeout', 45));

            $response = $pending->send($method, $baseUrl.$path, $data ? ['json' => $data] : []);
        } catch (ConnectionException $exception) {
            if (Context::has('diagnostic_id')) {
                RunDiagnostics::write('browser_request', 'connection_failed');
            }
            throw new RuntimeException('The private browser worker is unavailable. Start it and check BROWSER_WORKER_URL.', previous: $exception);
        }

        if (! $response->successful()) {
            $result = $response->json();
            if (Context::has('diagnostic_id')) {
                RunDiagnostics::write('browser_request', 'worker_rejected', ['http_status' => $response->status()]);
            }
            $message = is_array($result) && is_string($result['error'] ?? null)
                ? $result['error']
                : 'The browser worker request failed (HTTP '.$response->status().').';

            throw new RuntimeException($message);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function consumeNdjsonLine(string $line, callable $onEvent, ?callable $assertActive): ?array
    {
        $decoded = json_decode($line, true);
        if (! is_array($decoded)) {
            return null;
        }
        $assertActive?->__invoke();
        if (($decoded['type'] ?? null) === 'result' && is_array($decoded['turn'] ?? null)) {
            return $decoded['turn'];
        }
        if (is_string($decoded['type'] ?? null) && $decoded['type'] !== 'heartbeat') {
            $onEvent($decoded);
        }

        return null;
    }

    private function validateResult(mixed $result): array
    {
        if (! is_array($result)) {
            throw new RuntimeException('The browser worker returned an invalid response.');
        }

        $filenames = array_column($result['artifacts'] ?? [], 'filename');
        if (isset($result['artifact'])) {
            $filenames[] = $result['artifact'];
        }
        foreach ($filenames as $filename) {
            if (! is_string($filename) || ! preg_match('/\Abrowser-[a-zA-Z0-9-]+\.(png|zip)\z/', $filename)) {
                throw new RuntimeException('The browser worker returned an unsafe evidence filename.');
            }
        }
        if (isset($result['preview_artifact']) && (! is_string($result['preview_artifact'])
            || ! preg_match('/\Abrowser-[a-zA-Z0-9-]+\.png\z/', $result['preview_artifact']))) {
            throw new RuntimeException('The browser worker returned an unsafe evidence filename.');
        }

        return $result;
    }
}
