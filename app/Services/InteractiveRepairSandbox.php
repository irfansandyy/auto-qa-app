<?php

namespace App\Services;

use App\Models\QaRun;
use App\Services\GitHub\GitHubAppClient;
use FilesystemIterator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

class InteractiveRepairSandbox
{
    private const MAX_EXTRACT_FILES = 12_000;

    private const MAX_EXTRACT_BYTES = 512 * 1024 * 1024;

    private const MAX_OUTPUT_BYTES = 32_768;

    private const LOCKFILE_NAMES = [
        'composer.lock',
        'package-lock.json',
        'yarn.lock',
        'pnpm-lock.yaml',
        'bun.lock',
        'poetry.lock',
        'go.sum',
        'Cargo.lock',
        'Gemfile.lock',
    ];

    private const SAFE_JS_TOOLS = [
        'tsc', 'eslint', 'vitest', 'jest', 'prettier', 'vite', 'tailwindcss',
        'next', 'nuxt', 'astro', 'svelte-check', 'ng', 'biome', 'stylelint',
        'htmlhint', 'playwright', 'tsx', 'mocha', 'ava',
    ];

    private ?string $rootDir = null;

    private ?string $workspaceDir = null;

    private ?string $mode = null;

    private ?string $dockerImageId = null;

    private int $runId = 0;

    /** @var array<string, string> */
    private array $baselineHashes = [];

    /** @var list<array<string, mixed>> */
    private array $checks = [];

    private bool $prepared = false;

    public function __construct(private GitHubAppClient $github) {}

    public function __destruct()
    {
        $this->cleanup();
    }

    /** @return array{available: bool, mode: string, image: ?string, reason: ?string} */
    public function capability(): array
    {
        $configured = strtolower(trim((string) config('autoqa.sandbox_mode', 'auto')));
        if ($configured === 'disabled' || $configured === 'off' || $configured === 'false') {
            return ['available' => false, 'mode' => 'disabled', 'image' => null, 'reason' => 'sandbox_disabled'];
        }

        $image = trim((string) config('autoqa.sandbox_image', 'autoqa-sandbox:local'));
        if (in_array($configured, ['auto', 'docker'], true) && $image !== '' && preg_match('~^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,250}$~D', $image) === 1) {
            try {
                $inspect = Process::timeout(5)->run(['docker', 'image', 'inspect', '--format', '{{.Id}}', $image]);
                $id = trim($inspect->output());
                if ($inspect->successful() && preg_match('/^sha256:[a-f0-9]{64}$/D', $id) === 1) {
                    return ['available' => true, 'mode' => 'docker', 'image' => $id, 'reason' => null];
                }
            } catch (Throwable) {
            }
            if ($configured === 'docker') {
                return ['available' => false, 'mode' => 'docker', 'image' => null, 'reason' => 'docker_image_unavailable'];
            }
        }

        if (in_array($configured, ['auto', 'local'], true) && PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
            return ['available' => true, 'mode' => 'local', 'image' => null, 'reason' => null];
        }

        return ['available' => false, 'mode' => $configured, 'image' => null, 'reason' => 'runtime_unavailable'];
    }

    public function isPrepared(): bool
    {
        return $this->prepared && $this->workspaceDir !== null && is_dir($this->workspaceDir);
    }

    public function workspacePath(): ?string
    {
        return $this->workspaceDir;
    }

    public function activeMode(): ?string
    {
        return $this->mode;
    }

    /** @return list<array<string, mixed>> */
    public function checks(): array
    {
        return $this->checks;
    }

    /** @return array{mode: string, files: int} */
    public function prepare(QaRun $run, ?string $archivePath = null): array
    {
        if ($this->isPrepared()) {
            return ['mode' => (string) $this->mode, 'files' => count($this->baselineHashes)];
        }

        $capability = $this->capability();
        if (! $capability['available']) {
            throw new RuntimeException('Interactive repair sandbox is unavailable ('.($capability['reason'] ?? 'unavailable').').');
        }

        $this->mode = $capability['mode'];
        $this->dockerImageId = $capability['image'];
        $this->runId = max(0, (int) ($run->id ?: 0));
        $this->createDisposableDirectories($this->runId);

        $archive = $archivePath;
        if ($archive === null) {
            if (! preg_match('/^[a-f0-9]{40}$/iD', (string) $run->base_sha)) {
                throw new InvalidArgumentException('Sandbox preparation requires a valid commit SHA.');
            }
            $archive = $this->rootDir.'/source.tar.gz';
            $this->github->archiveSnapshot($run->project->repository_url, (string) $run->base_sha, $archive);
        }

        $this->extractArchive($archive, (string) $this->workspaceDir);
        $this->prepareRuntimeFiles((string) $this->workspaceDir);
        $this->baselineHashes = $this->snapshotFileHashes((string) $this->workspaceDir);
        $this->prepared = true;

        return ['mode' => (string) $this->mode, 'files' => count($this->baselineHashes)];
    }

    /**
     * Prepare a disposable sandbox workspace directly from an in-memory map of files (primarily for tests or local snapshots).
     *
     * @param  array<string, string>  $files
     * @return array{mode: string, files: int}
     */
    public function prepareFromFiles(array $files, int $runId = 0): array
    {
        $this->cleanup();

        $capability = $this->capability();
        if (! $capability['available']) {
            throw new RuntimeException('Interactive repair sandbox is unavailable ('.($capability['reason'] ?? 'unavailable').').');
        }

        $this->mode = $capability['mode'];
        $this->dockerImageId = $capability['image'];
        $this->runId = max(0, $runId);
        $this->createDisposableDirectories($this->runId);

        foreach ($files as $path => $content) {
            if (! is_string($path) || ! self::safeRelativePath($path) || self::excludedSource($path) || ! is_string($content)) {
                continue;
            }
            $destination = $this->workspaceDir.'/'.$path;
            $parent = dirname($destination);
            if (! is_dir($parent) && ! mkdir($parent, 0755, true)) {
                throw new RuntimeException('Could not create sandbox directory.');
            }
            file_put_contents($destination, $content);
        }

        $this->prepareRuntimeFiles((string) $this->workspaceDir);
        $this->baselineHashes = $this->snapshotFileHashes((string) $this->workspaceDir);
        $this->prepared = true;

        return ['mode' => (string) $this->mode, 'files' => count($this->baselineHashes)];
    }

    /** @param array<string, string> $files */
    public function syncFiles(array $files): void
    {
        if (! $this->isPrepared()) {
            throw new RuntimeException('Sandbox workspace must be prepared before syncing files.');
        }

        foreach ($files as $path => $content) {
            if (! is_string($path) || ! self::safeRelativePath($path) || self::excludedSource($path)) {
                throw new InvalidArgumentException("Unsafe sandbox file path '{$path}'.");
            }
            if (! is_string($content) || str_contains($content, "\0")) {
                throw new InvalidArgumentException("Unsupported binary content for '{$path}'.");
            }
            $destination = $this->workspaceDir.'/'.$path;
            $parent = dirname($destination);
            if (! is_dir($parent) && ! mkdir($parent, 0755, true)) {
                throw new RuntimeException("Could not create directory for '{$path}'.");
            }
            if (file_put_contents($destination, $content) === false) {
                throw new RuntimeException("Could not write '{$path}' into sandbox.");
            }
        }
    }

    /** @return array{ok: bool, exit_code: int, duration_ms: int, command: string, mode: string, stdout: string, stderr: string, hint?: string} */
    public function exec(string $command, int $timeout = 180, ?callable $assertActive = null, ?string $digest = null): array
    {
        if (! $this->isPrepared()) {
            throw new RuntimeException('Sandbox workspace is not prepared.');
        }

        $argv = $this->parseAndValidateCommand($command);
        $maxTimeout = max(10, min(600, (int) config('autoqa.sandbox_timeout', 300)));
        $effectiveTimeout = max(5, min($maxTimeout, $timeout));
        $started = hrtime(true);

        $containerName = null;
        if ($this->mode === 'docker' && $this->dockerImageId !== null) {
            $containerName = $this->containerName();
            $runArgv = $this->dockerCommand($argv, $containerName);
            $process = Process::timeout($effectiveTimeout)->start($runArgv);
        } else {
            $runArgv = $this->resolveLocalArgv($argv);
            $process = Process::path((string) $this->workspaceDir)
                ->env($this->isolatedEnvironment())
                ->timeout($effectiveTimeout)
                ->start($runArgv);
        }

        try {
            while ($process->running()) {
                $assertActive?->__invoke();
                Sleep::for(150)->milliseconds();
            }
            $result = $process->wait();
        } catch (Throwable $exception) {
            $process->stop(1);
            if ($containerName !== null) {
                $this->forceRemoveContainer($containerName);
            }
            throw $exception;
        }

        $durationMs = max(0, (int) round((hrtime(true) - $started) / 1_000_000));
        $stdout = $this->boundedOutput($result->output());
        $stderr = $this->boundedOutput($result->errorOutput());
        $exitCode = (int) ($result->exitCode() ?? ($result->successful() ? 0 : 1));
        $ok = $exitCode === 0;
        $hint = $ok ? null : $this->missingDependencyHint($argv);

        $record = [
            'ok' => $ok,
            'exit_code' => $exitCode,
            'duration_ms' => $durationMs,
            'command' => trim($command),
            'mode' => (string) $this->mode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            ...($hint !== null ? ['hint' => $hint] : []),
        ];
        $this->checks[] = [
            'command' => $record['command'],
            'ok' => $ok,
            'exit_code' => $exitCode,
            'duration_ms' => $durationMs,
            'mode' => $record['mode'],
            'digest' => $digest,
            'summary' => $this->summarizeCommandOutput($stdout, $stderr, $ok),
        ];

        return $record;
    }

    /**
     * Boot the sandboxed PHP/Laravel app briefly on an ephemeral loopback port and inspect HTTP responses & security headers.
     *
     * @param  list<string>  $paths
     * @return array{ok: bool, mode: string, responses: list<array<string, mixed>>, error: ?string, hint?: string}
     */
    public function httpSmokeCheck(array $paths = ['/'], ?string $digest = null): array
    {
        if (! $this->isPrepared()) {
            throw new RuntimeException('Sandbox workspace is not prepared.');
        }

        $normalized = [];
        foreach (array_slice($paths, 0, 8) as $path) {
            if (! is_string($path)) {
                continue;
            }
            $path = trim($path);
            if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '..')) {
                continue;
            }
            $normalized[] = $path;
        }
        if ($normalized === []) {
            $normalized = ['/'];
        }

        if (is_file($this->workspaceDir.'/artisan')
            && is_file($this->workspaceDir.'/composer.json')
            && ! is_file($this->workspaceDir.'/vendor/autoload.php')) {
            $hint = 'Fresh GitHub snapshots do not include vendor/. Run "composer install" (or "composer update <packages> --with-all-dependencies" when upgrading dependencies) via sandbox_exec first, then re-run sandbox_http_check.';
            $this->checks[] = [
                'command' => 'sandbox_http_check '.implode(' ', $normalized),
                'ok' => false,
                'exit_code' => 1,
                'duration_ms' => 0,
                'mode' => (string) $this->mode,
                'digest' => $digest,
                'summary' => 'vendor/autoload.php missing — run composer install/update first.',
            ];

            return [
                'ok' => false,
                'mode' => (string) $this->mode,
                'responses' => [],
                'error' => 'vendor/autoload.php is not installed yet in the sandbox workspace.',
                'hint' => $hint,
            ];
        }

        if ($this->mode === 'docker' && $this->dockerImageId !== null) {
            return $this->dockerHttpSmokeCheck($normalized, $digest);
        }

        $nodeHelper = base_path('sandbox/http-smoke-check.mjs');
        if (is_file($nodeHelper)) {
            $nodeCheck = $this->localNodeHttpSmokeCheck($nodeHelper, $normalized, $digest);
            if ($nodeCheck !== null) {
                return $nodeCheck;
            }
        }

        $docRoot = is_dir($this->workspaceDir.'/public') ? $this->workspaceDir.'/public' : (string) $this->workspaceDir;
        $port = $this->ephemeralLoopbackPort();
        $origin = 'http://127.0.0.1:'.$port;
        $env = [...$this->isolatedEnvironment(), 'APP_URL' => $origin];
        $server = Process::path((string) $this->workspaceDir)
            ->env($env)
            ->forever()
            ->start([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $docRoot]);

        $responses = [];
        $bootError = null;
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if (is_resource($socket)) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                if (! $server->running()) {
                    break;
                }
                Sleep::for(150)->milliseconds();
            }

            if (! $ready) {
                $bootError = 'Sandboxed HTTP preview server failed to start.';
            } else {
                foreach ($normalized as $path) {
                    try {
                        $res = Http::withOptions(['proxy' => ''])
                            ->withoutRedirecting()
                            ->connectTimeout(3)
                            ->timeout(8)
                            ->get($origin.$path);
                        $body = (string) $res->body();
                        preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $titleMatch);
                        $headerMap = [];
                        foreach ([
                            'content-type',
                            'strict-transport-security',
                            'content-security-policy',
                            'x-content-type-options',
                            'x-frame-options',
                            'referrer-policy',
                            'permissions-policy',
                        ] as $headerName) {
                            $val = $res->header($headerName);
                            if (is_string($val) && trim($val) !== '') {
                                $headerMap[$headerName] = mb_substr(trim($val), 0, 300);
                            }
                        }
                        $responses[] = [
                            'path' => $path,
                            'status' => $res->status(),
                            'headers' => $headerMap,
                            'title' => isset($titleMatch[1]) ? Str::squish(strip_tags($titleMatch[1])) : null,
                            'body_excerpt' => mb_substr(Str::squish(strip_tags($body)), 0, 400),
                            'error' => null,
                        ];
                    } catch (Throwable $exception) {
                        $responses[] = [
                            'path' => $path,
                            'status' => null,
                            'headers' => [],
                            'title' => null,
                            'body_excerpt' => '',
                            'error' => mb_substr($exception->getMessage(), 0, 240),
                        ];
                    }
                }
            }
        } finally {
            $server->stop(1);
        }

        $ok = $bootError === null && $responses !== [] && array_all(
            $responses,
            static fn (array $row): bool => is_int($row['status']) && $row['status'] >= 200 && $row['status'] < 400,
        );
        $this->checks[] = [
            'command' => 'sandbox_http_check '.implode(' ', $normalized),
            'ok' => $ok,
            'exit_code' => $ok ? 0 : 1,
            'duration_ms' => 0,
            'mode' => (string) $this->mode,
            'digest' => $digest,
            'summary' => $bootError ?? implode(', ', array_map(
                static fn (array $r): string => $r['path'].' -> HTTP '.($r['status'] ?? 'error'),
                $responses,
            )),
        ];

        return [
            'ok' => $ok,
            'mode' => (string) $this->mode,
            'responses' => $responses,
            'error' => $bootError,
        ];
    }

    /**
     * Collect all modified or newly created eligible text files inside the sandbox (including updated composer.lock / package-lock.json).
     *
     * @param  callable(string): bool  $isAllowedPath
     * @return array<string, string>
     */
    public function captureChangedFiles(
        callable $isAllowedPath,
        int $maxFiles = 40,
        int $maxFileBytes = 524_288,
        int $maxTotalBytes = 3_145_728,
    ): array {
        if (! $this->isPrepared()) {
            return [];
        }

        $changed = [];
        $totalBytes = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator((string) $this->workspaceDir, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isLink() || ! $entry->isFile()) {
                continue;
            }
            $relative = ltrim(str_replace('\\', '/', substr($entry->getPathname(), strlen((string) $this->workspaceDir))), '/');
            if (! self::safeRelativePath($relative) || self::excludedSource($relative)) {
                continue;
            }
            if (! $isAllowedPath($relative)) {
                continue;
            }
            $size = $entry->getSize();
            $limit = in_array(basename($relative), self::LOCKFILE_NAMES, true) ? max($maxFileBytes, 1_572_864) : $maxFileBytes;
            if ($size > $limit) {
                continue;
            }
            $hash = hash_file('sha256', $entry->getPathname());
            if ($hash === false || ($this->baselineHashes[$relative] ?? null) === $hash) {
                continue;
            }
            $content = file_get_contents($entry->getPathname());
            if (! is_string($content) || str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
                continue;
            }
            if (count($changed) >= $maxFiles || ($totalBytes + strlen($content)) > $maxTotalBytes) {
                continue;
            }
            $changed[$relative] = $content;
            $totalBytes += strlen($content);
        }

        ksort($changed);

        return $changed;
    }

    public function cleanup(): void
    {
        $this->prepared = false;
        if ($this->rootDir !== null && is_dir($this->rootDir)) {
            $this->removeDirectory($this->rootDir);
        }
        $this->rootDir = null;
        $this->workspaceDir = null;
        $this->baselineHashes = [];
    }

    /**
     * Strictly tokenize and validate an engineering command without any shell expansion.
     *
     * @return list<string>
     */
    public function parseAndValidateCommand(string $command): array
    {
        $command = trim($command);
        if ($command === '' || strlen($command) > 600) {
            throw new InvalidArgumentException('Sandbox command must be a non-empty string up to 600 characters.');
        }
        if (preg_match('/[\x00-\x1f\x7f;|&`<>]/', $command) === 1 || str_contains($command, '$(')) {
            throw new InvalidArgumentException('Sandbox commands must be a single direct command without shell operators, pipes, redirections, or subshells.');
        }

        $tokens = $this->tokenize($command);
        if ($tokens === []) {
            throw new InvalidArgumentException('Sandbox command could not be parsed.');
        }

        foreach ($tokens as $index => $token) {
            if ($index > 0 && (preg_match('#(?:^|/)\.\.(?:/|$)#', $token) === 1 || str_starts_with($token, '/') || str_starts_with($token, '~'))) {
                throw new InvalidArgumentException("Sandbox command argument '{$token}' must stay inside the workspace.");
            }
        }

        $binary = $tokens[0];
        $sub = $tokens[1] ?? null;

        if ($binary === 'composer') {
            $allowed = ['install', 'update', 'require', 'remove', 'audit', 'validate', 'show', 'outdated', 'dump-autoload', 'why', 'why-not', 'test'];
            if (! is_string($sub) || ! in_array($sub, $allowed, true)) {
                throw new InvalidArgumentException('Allowed composer subcommands: '.implode(', ', $allowed).'.');
            }
            foreach ($tokens as $token) {
                if (in_array($token, ['-d', '--working-dir'], true) || str_starts_with($token, '--working-dir=')) {
                    throw new InvalidArgumentException('Changing working directory is not allowed in the sandbox.');
                }
            }
            if (! in_array('--no-interaction', $tokens, true) && ! in_array('-n', $tokens, true)) {
                $tokens[] = '--no-interaction';
            }

            return $tokens;
        }

        if (in_array($binary, ['npm', 'pnpm', 'yarn'], true)) {
            $allowed = ['install', 'ci', 'update', 'upgrade', 'audit', 'run', 'test', 'ls', 'outdated', 'exec'];
            if (! is_string($sub) || ! in_array($sub, $allowed, true)) {
                throw new InvalidArgumentException("Allowed {$binary} subcommands: ".implode(', ', $allowed).'.');
            }
            if ($sub === 'run') {
                $script = $tokens[2] ?? '';
                if (! is_string($script) || ! preg_match('/\A[a-zA-Z0-9:_-]{1,64}\z/', $script)) {
                    throw new InvalidArgumentException("Invalid {$binary} script name.");
                }
            }
            if ($sub === 'exec') {
                $tool = $tokens[2] ?? '';
                if (! is_string($tool) || ! in_array($tool, self::SAFE_JS_TOOLS, true)) {
                    throw new InvalidArgumentException("Allowed {$binary} exec tools: ".implode(', ', self::SAFE_JS_TOOLS).'.');
                }
            }

            return $tokens;
        }

        if ($binary === 'npx') {
            if (! is_string($sub) || ! in_array($sub, self::SAFE_JS_TOOLS, true)) {
                throw new InvalidArgumentException('Allowed npx tools: '.implode(', ', self::SAFE_JS_TOOLS).'.');
            }

            return $tokens;
        }

        if (str_starts_with(ltrim($binary, './'), 'node_modules/.bin/')) {
            $tool = substr(ltrim($binary, './'), strlen('node_modules/.bin/'));
            if (! in_array($tool, self::SAFE_JS_TOOLS, true)) {
                throw new InvalidArgumentException('Allowed node_modules/.bin tools: '.implode(', ', self::SAFE_JS_TOOLS).'.');
            }
            $tokens[0] = 'node_modules/.bin/'.$tool;

            return $tokens;
        }

        if ($binary === 'node') {
            if ($sub === '--check' && isset($tokens[2]) && self::safeRelativePath($tokens[2])) {
                return $tokens;
            }
            if ($sub === '--test') {
                return $tokens;
            }
            if (in_array($sub, ['-v', '--version'], true) && count($tokens) === 2) {
                return $tokens;
            }

            throw new InvalidArgumentException('Allowed node invocations: node --check <file>, node --test [paths], or node -v.');
        }

        if ($binary === 'php') {
            if ($sub === '-l' && isset($tokens[2]) && self::safeRelativePath($tokens[2])) {
                return $tokens;
            }
            if (in_array($sub, ['-v', '-m'], true) && count($tokens) === 2) {
                return $tokens;
            }
            if ($sub === 'artisan') {
                $artisanSub = $tokens[2] ?? '';
                $allowedArtisan = [
                    'test', 'route:list', 'about', 'migrate', 'migrate:fresh', 'migrate:status',
                    'config:clear', 'view:clear', 'cache:clear', 'optimize:clear', 'package:discover', 'list',
                ];
                if (! is_string($artisanSub) || ! in_array($artisanSub, $allowedArtisan, true)) {
                    throw new InvalidArgumentException('Allowed php artisan subcommands: '.implode(', ', $allowedArtisan).'.');
                }
                if (! in_array('--no-interaction', $tokens, true)) {
                    $tokens[] = '--no-interaction';
                }

                return $tokens;
            }
            if (is_string($sub) && in_array(ltrim($sub, './'), [
                'vendor/bin/phpunit', 'vendor/bin/pest', 'vendor/bin/pint', 'vendor/bin/phpstan', 'vendor/bin/psalm',
            ], true)) {
                return $tokens;
            }

            throw new InvalidArgumentException('Allowed php invocations: php -l <file>, php artisan <subcommand>, or php vendor/bin/<tool>.');
        }

        if (in_array(ltrim($binary, './'), [
            'vendor/bin/phpunit', 'vendor/bin/pest', 'vendor/bin/pint', 'vendor/bin/phpstan', 'vendor/bin/psalm',
        ], true)) {
            $tokens[0] = ltrim($binary, './');

            return $tokens;
        }

        if (in_array($binary, ['python3', 'python'], true)) {
            if ($sub === '-m' && is_string($tokens[2] ?? null)) {
                $module = $tokens[2];
                if ($module === 'py_compile' && isset($tokens[3]) && self::safeRelativePath($tokens[3])) {
                    return $tokens;
                }
                if (in_array($module, ['pytest', 'unittest', 'ruff', 'flake8', 'mypy'], true)) {
                    return $tokens;
                }
                if ($module === 'pip' && in_array($tokens[3] ?? null, ['install', 'list', 'check'], true)) {
                    return $tokens;
                }
            }
            if ($sub === 'manage.py' && in_array($tokens[2] ?? null, ['test', 'check'], true)) {
                return $tokens;
            }

            throw new InvalidArgumentException('Allowed python invocations: python3 -m py_compile <file>, python3 -m pytest|unittest|ruff|mypy|pip, or python3 manage.py test|check.');
        }

        if (in_array($binary, ['pytest', 'ruff', 'mypy', 'flake8', 'rspec', 'rubocop'], true)) {
            return $tokens;
        }

        if ($binary === 'pip' && in_array($sub, ['install', 'list', 'check'], true)) {
            return $tokens;
        }

        if ($binary === 'go' && in_array($sub, ['test', 'vet', 'build'], true)) {
            return $tokens;
        }

        if ($binary === 'cargo' && in_array($sub, ['test', 'check', 'clippy', 'build'], true)) {
            return $tokens;
        }

        if ($binary === 'bundle' && in_array($sub, ['install', 'exec', 'audit'], true)) {
            if ($sub === 'exec' && ! in_array($tokens[2] ?? null, ['rspec', 'rubocop', 'rails', 'rake'], true)) {
                throw new InvalidArgumentException('Allowed bundle exec tools: rspec, rubocop, rails, rake.');
            }

            return $tokens;
        }

        throw new InvalidArgumentException("Command '{$binary}' is not in the sandbox allowlist (use composer, npm, pnpm, yarn, npx, node, php, python3, pytest, pip, ruff, go, cargo, or bundle).");
    }

    public static function safeRelativePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 512 || ! preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public static function excludedSource(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if (in_array(strtolower($segment), ['.git', '.aws', '.ssh', 'vendor', 'node_modules', 'storage', 'secrets', 'credentials', 'private_keys', 'private-keys'], true)
                || preg_match('/^(?:\.env(?:\..*)?|auth\.json|credentials(?:\..*)?|secrets?(?:\..*)?|__autoqa.*|.*\.sqlite)$/iD', $segment)
                || preg_match('/\.(pem|key|p12|pfx)$/iD', $segment)) {
                return true;
            }
        }

        return str_starts_with($path, 'bootstrap/cache/') || $path === 'public/hot'
            || $path === 'public/build' || str_starts_with($path, 'public/build/');
    }

    private function createDisposableDirectories(int $runId): void
    {
        $baseRoot = $this->sandboxBaseRoot();
        if (! is_dir($baseRoot) && ! mkdir($baseRoot, 0755, true)) {
            throw new RuntimeException('Could not initialize sandbox root directory.');
        }
        $this->pruneStaleWorkspaces($baseRoot);

        $root = $baseRoot.'/sandbox-'.$runId.'-'.Str::uuid();
        $workspace = $root.'/workspace';
        $tmp = $root.'/tmp';
        $composer = $root.'/composer';
        $npm = $root.'/npm';

        foreach ([$root, $workspace, $tmp, $composer, $npm] as $dir) {
            if (! is_dir($dir) && ! mkdir($dir, 0755, true)) {
                throw new RuntimeException('Could not initialize disposable sandbox workspace.');
            }
        }

        $this->rootDir = $root;
        $this->workspaceDir = $workspace;
    }

    private function sandboxBaseRoot(): string
    {
        $configured = trim((string) config('autoqa.sandbox_workspace_root', ''));
        if ($configured !== '' && str_starts_with($configured, '/') && ! str_contains($configured, '..')) {
            return rtrim($configured, '/');
        }

        return storage_path('app/qa');
    }

    private function pruneStaleWorkspaces(string $baseRoot, int $maxAgeSeconds = 7200): void
    {
        $entries = @scandir($baseRoot);
        if (! is_array($entries)) {
            return;
        }

        $cutoff = time() - max(300, $maxAgeSeconds);
        foreach ($entries as $entry) {
            if (! str_starts_with($entry, 'sandbox-')) {
                continue;
            }
            $path = $baseRoot.'/'.$entry;
            if (! is_dir($path) || is_link($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if (is_int($mtime) && $mtime < $cutoff) {
                $this->removeDirectory($path);
            }
        }
    }

    private function containerName(): string
    {
        return 'autoqa-sbx-'.$this->runId.'-'.strtolower(Str::random(10));
    }

    private function forceRemoveContainer(string $containerName): void
    {
        try {
            Process::timeout(10)->run(['docker', 'rm', '-f', $containerName]);
        } catch (Throwable) {
        }
    }

    /**
     * @param  list<string>  $argv
     */
    private function missingDependencyHint(array $argv): ?string
    {
        $binary = $argv[0] ?? '';
        $sub = $argv[1] ?? '';
        if ((($binary === 'php' && ($sub === 'artisan' || str_starts_with((string) $sub, 'vendor/bin/')))
                || str_starts_with($binary, 'vendor/bin/'))
            && is_file($this->workspaceDir.'/composer.json')
            && ! is_file($this->workspaceDir.'/vendor/autoload.php')) {
            return 'vendor/autoload.php is not installed yet in this fresh sandbox snapshot. Run "composer install" (or "composer update <packages> --with-all-dependencies" when upgrading dependencies) via sandbox_exec first, then re-run this command.';
        }
        if ((in_array($binary, ['npm', 'pnpm', 'yarn', 'npx'], true) || str_starts_with($binary, 'node_modules/.bin/'))
            && ! in_array($sub, ['install', 'ci', 'update', 'upgrade'], true)
            && is_file($this->workspaceDir.'/package.json')
            && ! is_dir($this->workspaceDir.'/node_modules')) {
            $installCmd = is_file($this->workspaceDir.'/pnpm-lock.yaml')
                ? 'pnpm install --frozen-lockfile'
                : (is_file($this->workspaceDir.'/yarn.lock') ? 'yarn install --frozen-lockfile' : (is_file($this->workspaceDir.'/package-lock.json') ? 'npm ci' : 'npm install'));

            return "node_modules/ is not installed yet in this fresh sandbox snapshot. Run \"{$installCmd}\" via sandbox_exec first, then re-run this command.";
        }
        if (in_array($binary, ['pytest', 'python3', 'python'], true)
            && $sub !== 'pip'
            && ($argv[2] ?? null) !== 'pip'
            && is_file($this->workspaceDir.'/requirements.txt')) {
            return 'If a Python module was not found, run "pip install -r requirements.txt" via sandbox_exec first, then re-run your test command.';
        }

        return null;
    }

    /**
     * @param  list<string>  $paths
     * @return array{ok: bool, mode: string, runtime?: string, responses: list<array<string, mixed>>, error: ?string, hint?: string}|null
     */
    private function localNodeHttpSmokeCheck(string $scriptPath, array $paths, ?string $digest): ?array
    {
        try {
            $env = [
                ...$this->isolatedEnvironment(),
                'AUTOQA_SANDBOX_WORKSPACE' => (string) $this->workspaceDir,
                'AUTOQA_PHP_BINARY' => PHP_BINARY,
            ];
            $result = Process::path((string) $this->workspaceDir)
                ->env($env)
                ->timeout(45)
                ->run(['node', $scriptPath, ...$paths]);
        } catch (Throwable) {
            return null;
        }

        $decoded = json_decode(trim($result->output()), true);
        if (! is_array($decoded)) {
            return null;
        }

        return $this->finalizeSmokeCheckResult($decoded, 'local', $paths, $digest);
    }

    /**
     * @param  list<string>  $paths
     * @return array{ok: bool, mode: string, runtime?: string, responses: list<array<string, mixed>>, error: ?string, hint?: string}
     */
    private function dockerHttpSmokeCheck(array $paths, ?string $digest = null): array
    {
        $containerName = $this->containerName();
        $runArgv = $this->dockerCommand(
            ['node', '/usr/local/bin/autoqa-http-check.mjs', ...$paths],
            $containerName,
            networkNone: true,
        );
        $process = Process::timeout(60)->start($runArgv);
        try {
            $result = $process->wait();
        } catch (Throwable $exception) {
            $process->stop(1);
            $this->forceRemoveContainer($containerName);
            throw $exception;
        }

        $raw = trim($result->output());
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            $error = 'Sandboxed HTTP preview check returned invalid output.';
            $stderr = trim($result->errorOutput());
            if ($stderr !== '') {
                $error .= ' '.mb_substr($stderr, 0, 200);
            }
            $this->checks[] = [
                'command' => 'sandbox_http_check '.implode(' ', $paths),
                'ok' => false,
                'exit_code' => (int) ($result->exitCode() ?? 1),
                'duration_ms' => 0,
                'mode' => 'docker',
                'digest' => $digest,
                'summary' => $error,
            ];

            return [
                'ok' => false,
                'mode' => 'docker',
                'responses' => [],
                'error' => $error,
            ];
        }

        return $this->finalizeSmokeCheckResult($decoded, 'docker', $paths, $digest);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<string>  $paths
     * @return array{ok: bool, mode: string, runtime?: string, responses: list<array<string, mixed>>, error: ?string, hint?: string}
     */
    private function finalizeSmokeCheckResult(array $decoded, string $mode, array $paths, ?string $digest): array
    {
        $responses = is_array($decoded['responses'] ?? null) ? array_values($decoded['responses']) : [];
        $bootError = is_string($decoded['error'] ?? null) && trim($decoded['error']) !== '' ? $decoded['error'] : null;
        $hint = is_string($decoded['hint'] ?? null) && trim($decoded['hint']) !== '' ? $decoded['hint'] : null;
        $runtime = is_string($decoded['runtime'] ?? null) ? $decoded['runtime'] : null;
        $ok = (bool) ($decoded['ok'] ?? false) && $bootError === null && $responses !== [];

        $this->checks[] = [
            'command' => 'sandbox_http_check '.implode(' ', $paths),
            'ok' => $ok,
            'exit_code' => $ok ? 0 : 1,
            'duration_ms' => 0,
            'mode' => $mode,
            'digest' => $digest,
            'summary' => $bootError ?? implode(', ', array_map(
                static fn (array $r): string => ($r['path'] ?? '/').' -> HTTP '.($r['status'] ?? 'error'),
                $responses,
            )),
        ];

        return [
            'ok' => $ok,
            'mode' => $mode,
            ...($runtime !== null ? ['runtime' => $runtime] : []),
            'responses' => $responses,
            'error' => $bootError,
            ...($hint !== null ? ['hint' => $hint] : []),
        ];
    }

    /** @return array<string, string> */
    private function isolatedEnvironment(): array
    {
        $root = (string) $this->rootDir;
        $workspace = (string) $this->workspaceDir;
        $path = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

        return [
            'PATH' => $path,
            'HOME' => $root.'/tmp',
            'TMPDIR' => $root.'/tmp',
            'COMPOSER_HOME' => $root.'/composer',
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'npm_config_cache' => $root.'/npm',
            'CI' => 'true',
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_URL' => 'http://127.0.0.1:8000',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $workspace.'/database/autoqa_sandbox.sqlite',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr',
        ];
    }

    /**
     * @param  list<string>  $argv
     * @return list<string>
     */
    private function resolveLocalArgv(array $argv): array
    {
        if ($argv[0] === 'php') {
            $argv[0] = PHP_BINARY;
        } elseif (str_starts_with($argv[0], 'vendor/bin/')) {
            array_unshift($argv, PHP_BINARY);
        }

        return $argv;
    }

    /**
     * @param  list<string>  $argv
     * @return list<string>
     */
    private function dockerCommand(array $argv, ?string $containerName = null, bool $networkNone = false): array
    {
        $workspace = (string) $this->workspaceDir;
        $composer = $this->rootDir.'/composer';
        $npm = $this->rootDir.'/npm';
        $memory = trim((string) config('autoqa.sandbox_memory', '2g'));
        if (preg_match('/^[0-9]+[kmg]$/iD', $memory) !== 1) {
            $memory = '2g';
        }
        $cpus = trim((string) config('autoqa.sandbox_cpus', '1.5'));
        if (preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $cpus) !== 1 || (float) $cpus <= 0) {
            $cpus = '1.5';
        }
        $pids = max(64, min(1024, (int) config('autoqa.sandbox_pids', 256)));
        $tmpfsSize = trim((string) config('autoqa.sandbox_tmpfs_size', '512m'));
        if (preg_match('/^[0-9]+[kmg]$/iD', $tmpfsSize) !== 1) {
            $tmpfsSize = '512m';
        }

        $command = [
            'docker', 'run', '--rm', '--pull', 'never',
            '--init',
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--memory', $memory,
            '--cpus', $cpus,
            '--pids-limit', (string) $pids,
            '--tmpfs', '/tmp:rw,nosuid,nodev,size='.$tmpfsSize,
            '--label', 'autoqa.sandbox=true',
            '--label', 'autoqa.run_id='.$this->runId,
            '--user', '1000:1000',
            '--workdir', '/workspace',
        ];
        if ($containerName !== null) {
            $command[] = '--name';
            $command[] = $containerName;
        }
        if ($networkNone) {
            $command[] = '--network';
            $command[] = 'none';
        }

        return [
            ...$command,
            '--mount', 'type=bind,source='.$workspace.',target=/workspace',
            '--mount', 'type=bind,source='.$composer.',target=/var/cache/autoqa-composer',
            '--mount', 'type=bind,source='.$npm.',target=/var/cache/autoqa-npm',
            '-e', 'APP_ENV=testing',
            '-e', 'APP_DEBUG=false',
            '-e', 'APP_KEY=base64:'.base64_encode(random_bytes(32)),
            '-e', 'DB_CONNECTION=sqlite',
            '-e', 'DB_DATABASE=/workspace/database/autoqa_sandbox.sqlite',
            '-e', 'CACHE_STORE=array',
            '-e', 'SESSION_DRIVER=array',
            '-e', 'QUEUE_CONNECTION=sync',
            '-e', 'MAIL_MAILER=array',
            '-e', 'COMPOSER_HOME=/var/cache/autoqa-composer',
            '-e', 'COMPOSER_NO_INTERACTION=1',
            '-e', 'npm_config_cache=/var/cache/autoqa-npm',
            '-e', 'CI=true',
            (string) $this->dockerImageId,
            ...$argv,
        ];
    }

    private function prepareRuntimeFiles(string $workspace): void
    {
        if (is_file($workspace.'/artisan')) {
            foreach (['bootstrap/cache', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'database'] as $dir) {
                $full = $workspace.'/'.$dir;
                if (! is_dir($full)) {
                    mkdir($full, 0755, true);
                }
            }
            $sqlite = $workspace.'/database/autoqa_sandbox.sqlite';
            if (! is_file($sqlite)) {
                touch($sqlite);
            }
            $envFile = $workspace.'/.env';
            if (! is_file($envFile)) {
                $appKey = 'base64:'.base64_encode(random_bytes(32));
                $dbPath = $this->mode === 'docker' ? '/workspace/database/autoqa_sandbox.sqlite' : $sqlite;
                file_put_contents($envFile, implode("\n", [
                    'APP_NAME=Sandbox',
                    'APP_ENV=testing',
                    'APP_KEY='.$appKey,
                    'APP_DEBUG=false',
                    'APP_URL=http://127.0.0.1:8000',
                    'DB_CONNECTION=sqlite',
                    'DB_DATABASE='.$dbPath,
                    'SESSION_DRIVER=array',
                    'CACHE_STORE=array',
                    'QUEUE_CONNECTION=sync',
                    'MAIL_MAILER=array',
                ])."\n");
            }
        }
    }

    /** @return array<string, string> */
    private function snapshotFileHashes(string $workspace): array
    {
        $hashes = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isLink() || ! $entry->isFile()) {
                continue;
            }
            $relative = ltrim(str_replace('\\', '/', substr($entry->getPathname(), strlen($workspace))), '/');
            if (! self::safeRelativePath($relative) || self::excludedSource($relative)) {
                continue;
            }
            $hash = hash_file('sha256', $entry->getPathname());
            if ($hash !== false) {
                $hashes[$relative] = $hash;
            }
        }

        return $hashes;
    }

    private function extractArchive(string $archive, string $workspace): void
    {
        $stream = gzopen($archive, 'rb');
        if ($stream === false) {
            throw new RuntimeException('The repository snapshot archive could not be opened.');
        }

        $maxFiles = max(1_000, (int) config('autoqa.sandbox_max_extract_files', self::MAX_EXTRACT_FILES));
        $maxBytes = max(16 * 1024 * 1024, (int) config('autoqa.sandbox_max_extract_bytes', self::MAX_EXTRACT_BYTES));
        $root = null;
        $total = 0;
        $count = 0;
        $next = [];
        $seen = [];

        try {
            while (true) {
                $header = $this->readExact($stream, 512);
                if ($header === str_repeat("\0", 512)) {
                    break;
                }
                if (++$count > $maxFiles) {
                    throw new RuntimeException('The repository snapshot contains too many entries.');
                }
                $checksum = array_sum(unpack('C*', substr_replace($header, str_repeat(' ', 8), 148, 8)));
                if ($this->tarNumber(substr($header, 148, 8)) !== $checksum) {
                    throw new RuntimeException('The repository snapshot archive has an invalid checksum.');
                }
                $name = rtrim(substr($header, 0, 100), "\0");
                $prefix = rtrim(substr($header, 345, 155), "\0");
                if ($prefix !== '') {
                    $name = $prefix.'/'.$name;
                }
                $size = $this->tarNumber(substr($header, 124, 12));
                $type = $header[156];

                if (in_array($type, ['x', 'g', 'L'], true)) {
                    if ($size > 16_384) {
                        throw new RuntimeException('The archive has oversized extended headers.');
                    }
                    $metadata = $this->readExact($stream, (int) (ceil($size / 512) * 512));
                    $metadata = substr($metadata, 0, $size);
                    $values = $type === 'L' ? ['path' => rtrim($metadata, "\0\n")] : $this->paxValues($metadata);
                    if ($type !== 'g') {
                        $next = $values;
                    }

                    continue;
                }

                $name = rtrim($next['path'] ?? $name, '/');
                $next = [];
                $padded = (int) (ceil($size / 512) * 512);
                $bytes = $padded > 0 ? $this->readExact($stream, $padded) : '';

                if (! in_array($type, ['0', "\0", '5'], true) || ! self::safeRelativePath($name)) {
                    continue;
                }
                [$entryRoot, $relative] = array_pad(explode('/', $name, 2), 2, '');
                $root ??= $entryRoot;
                if ($entryRoot !== $root || isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                if ($relative === '' || self::excludedSource($relative)) {
                    continue;
                }
                if ($size > 16 * 1024 * 1024 || ($total += $size) > $maxBytes) {
                    continue;
                }

                $destination = $workspace.'/'.$relative;
                if ($type === '5') {
                    if (! is_dir($destination)) {
                        mkdir($destination, 0755, true);
                    }

                    continue;
                }
                if (! is_dir(dirname($destination))) {
                    mkdir(dirname($destination), 0755, true);
                }
                if (! is_dir($destination)) {
                    file_put_contents($destination, substr($bytes, 0, $size));
                    chmod($destination, 0644);
                }
            }
        } finally {
            gzclose($stream);
        }
    }

    private function readExact(mixed $stream, int $length): string
    {
        $result = '';
        while (strlen($result) < $length && ! gzeof($stream)) {
            $chunk = gzread($stream, min(65_536, $length - strlen($result)));
            if ($chunk === false) {
                throw new RuntimeException('The repository snapshot archive could not be read.');
            }
            $result .= $chunk;
        }
        if (strlen($result) !== $length) {
            throw new RuntimeException('The repository snapshot archive is truncated.');
        }

        return $result;
    }

    private function tarNumber(string $field): int
    {
        $number = trim($field, " \0");
        if ($number === '' || ! preg_match('/^[0-7]{1,12}$/D', $number)) {
            return 0;
        }

        return (int) octdec($number);
    }

    /** @return array<string, string> */
    private function paxValues(string $data): array
    {
        $result = [];
        while ($data !== '') {
            $space = strpos($data, ' ');
            if ($space === false || ! ctype_digit(substr($data, 0, $space))) {
                break;
            }
            $length = (int) substr($data, 0, $space);
            if ($length <= $space + 2 || $length > strlen($data)) {
                break;
            }
            $record = substr($data, $space + 1, $length - $space - 2);
            $equals = strpos($record, '=');
            if ($equals !== false) {
                $result[substr($record, 0, $equals)] = substr($record, $equals + 1);
            }
            $data = substr($data, $length);
        }

        return $result;
    }

    /** @return list<string> */
    private function tokenize(string $command): array
    {
        $tokens = [];
        $current = '';
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $ch = $command[$i];
            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null;
                } else {
                    $current .= $ch;
                }

                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;

                continue;
            }
            if (ctype_space($ch)) {
                if ($current !== '') {
                    $tokens[] = $current;
                    $current = '';
                }

                continue;
            }
            $current .= $ch;
        }
        if ($quote !== null) {
            throw new InvalidArgumentException('Unclosed quote in sandbox command.');
        }
        if ($current !== '') {
            $tokens[] = $current;
        }

        return $tokens;
    }

    private function boundedOutput(string $text): string
    {
        $cleaned = preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $text) ?? $text;
        $cleaned = preg_replace(
            [
                '/\bAIza[0-9A-Za-z_-]{20,}\b/',
                '/\bsk-[0-9A-Za-z_-]{16,}\b/',
                '/\bgh[pousr]_[0-9A-Za-z]{20,}\b/',
                '/\bBearer\s+[^\s]{16,}/i',
            ],
            '[redacted]',
            $cleaned,
        ) ?? $cleaned;
        if (strlen($cleaned) <= self::MAX_OUTPUT_BYTES) {
            return trim($cleaned);
        }

        $head = mb_strcut($cleaned, 0, 12_000);
        $tail = mb_strcut($cleaned, strlen($cleaned) - 18_000);

        return trim($head."\n...[output truncated]...\n".$tail);
    }

    private function summarizeCommandOutput(string $stdout, string $stderr, bool $ok): string
    {
        $combined = trim($stdout !== '' ? $stdout : $stderr);
        if ($combined === '') {
            return $ok ? 'Passed' : 'Failed';
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $combined)), static fn (string $l): bool => $l !== ''));
        $tail = array_slice($lines, -2);

        return mb_substr(implode(' | ', $tail), 0, 220);
    }

    private function ephemeralLoopbackPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (! is_resource($socket)) {
            throw new RuntimeException('Could not allocate an ephemeral loopback port for sandbox smoke check.');
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (! is_string($name) || ! str_contains($name, ':')) {
            throw new RuntimeException('Could not determine ephemeral sandbox port.');
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
