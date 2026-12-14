<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\GitHub\GitHubAppClient;
use App\Services\InteractiveRepairSandbox;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Tests\TestCase;

class InteractiveRepairSandboxTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_command_allowlist_permits_engineering_commands_and_blocks_shell_injection_or_traversal(): void
    {
        $sandbox = app(InteractiveRepairSandbox::class);

        $this->assertSame(
            ['composer', 'update', 'laravel/framework', '--with-all-dependencies', '--no-interaction'],
            $sandbox->parseAndValidateCommand('composer update laravel/framework --with-all-dependencies'),
        );
        $this->assertSame(
            ['php', 'artisan', 'test', '--compact', '--no-interaction'],
            $sandbox->parseAndValidateCommand('php artisan test --compact'),
        );
        $this->assertSame(
            ['npm', 'run', 'build'],
            $sandbox->parseAndValidateCommand('npm run build'),
        );
        $this->assertSame(
            ['vendor/bin/phpunit', '--filter', 'SecurityHeadersTest'],
            $sandbox->parseAndValidateCommand('./vendor/bin/phpunit --filter SecurityHeadersTest'),
        );

        foreach ([
            'rm -rf /',
            'composer update && cat /etc/passwd',
            'php -l ../../.env',
            'php artisan test; echo pwned',
            'composer install -d /tmp',
            'curl https://evil.example',
            'php -r "echo getenv(\'GEMINI_API_KEY_1\');"',
        ] as $unsafe) {
            try {
                $sandbox->parseAndValidateCommand($unsafe);
                $this->fail("Expected unsafe command to be rejected: {$unsafe}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_local_isolated_sandbox_executes_checks_smoke_tests_http_and_captures_modified_files_cleanly(): void
    {
        config(['autoqa.sandbox_mode' => 'local']);
        $sandbox = app(InteractiveRepairSandbox::class);

        $info = $sandbox->prepareFromFiles([
            'composer.json' => json_encode(['name' => 'demo/app', 'require' => ['laravel/framework' => '^11.0']], JSON_PRETTY_PRINT),
            'public/index.php' => "<?php\nheader('X-Content-Type-Options: nosniff');\nheader('X-Frame-Options: DENY');\necho '<title>Sandbox OK</title><p>Hello</p>';\n",
            'app/Broken.php' => "<?php\nfunction ok(): int { return 1; }\n",
        ], 42);

        $workspace = $sandbox->workspacePath();
        $this->assertSame('local', $info['mode']);
        $this->assertNotNull($workspace);
        $this->assertDirectoryExists($workspace);

        $lintOk = $sandbox->exec('php -l app/Broken.php');
        $this->assertTrue($lintOk['ok']);
        $this->assertSame(0, $lintOk['exit_code']);

        $sandbox->syncFiles([
            'app/Broken.php' => "<?php\nfunction ok(): int { return 2; }\n",
            'app/Http/Middleware/SecurityHeaders.php' => "<?php\nnamespace App\\Http\\Middleware;\nclass SecurityHeaders {}\n",
            'composer.lock' => '{"packages":[{"name":"laravel/framework","version":"v11.44.0"}]}',
        ]);

        $lintNew = $sandbox->exec('php -l app/Http/Middleware/SecurityHeaders.php');
        $this->assertTrue($lintNew['ok']);

        $smoke = $sandbox->httpSmokeCheck(['/']);
        $this->assertTrue($smoke['ok']);
        $this->assertSame(200, $smoke['responses'][0]['status']);
        $this->assertSame('nosniff', $smoke['responses'][0]['headers']['x-content-type-options'] ?? null);
        $this->assertSame('Sandbox OK', $smoke['responses'][0]['title']);

        $captured = $sandbox->captureChangedFiles(static fn (string $path): bool => true);
        $this->assertArrayHasKey('app/Broken.php', $captured);
        $this->assertArrayHasKey('app/Http/Middleware/SecurityHeaders.php', $captured);
        $this->assertArrayHasKey('composer.lock', $captured);
        $this->assertArrayNotHasKey('.env', $captured);
        $this->assertArrayNotHasKey('public/index.php', $captured);
        $this->assertGreaterThanOrEqual(3, count($sandbox->checks()));

        $sandbox->cleanup();
        $this->assertDirectoryDoesNotExist($workspace);
    }

    public function test_concurrent_users_get_separate_job_locks_while_same_project_stays_serialized(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $projectA = Project::factory()->for($userA)->create();
        $projectB = Project::factory()->for($userB)->create();

        $runA1 = QaRun::factory()->for($projectA)->create();
        $runA2 = QaRun::factory()->for($projectA)->create();
        $runB1 = QaRun::factory()->for($projectB)->create();

        $lockA1 = (new ExecuteQaRun($runA1->id))->middleware()[0];
        $lockA2 = (new ExecuteQaRun($runA2->id))->middleware()[0];
        $lockB1 = (new ExecuteQaRun($runB1->id))->middleware()[0];

        $this->assertInstanceOf(WithoutOverlapping::class, $lockA1);
        $this->assertInstanceOf(WithoutOverlapping::class, $lockA2);
        $this->assertInstanceOf(WithoutOverlapping::class, $lockB1);
        $this->assertSame($lockA1->key, $lockA2->key);
        $this->assertNotSame($lockA1->key, $lockB1->key);
        $this->assertSame('autoqa-project-'.$projectA->id, $lockA1->key);
        $this->assertSame('autoqa-project-'.$projectB->id, $lockB1->key);
    }

    /**
     * sandbox_workspace_root only accepts POSIX absolute paths (production runs on Linux),
     * so a Windows temp directory such as C:\... is rejected by design.
     */
    private function skipWithoutPosixPaths(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sandbox_workspace_root requires a POSIX absolute path.');
        }
    }

    public function test_concurrent_sandboxes_use_distinct_isolated_directories_and_prune_stale_workspaces(): void
    {
        $this->skipWithoutPosixPaths();
        $customRoot = sys_get_temp_dir().'/autoqa-sandbox-root-'.substr(md5((string) microtime(true)), 0, 8);
        mkdir($customRoot, 0755, true);
        $staleDir = $customRoot.'/sandbox-999-stale';
        mkdir($staleDir, 0755, true);
        touch($staleDir, time() - 10_800);

        config([
            'autoqa.sandbox_mode' => 'local',
            'autoqa.sandbox_workspace_root' => $customRoot,
        ]);

        $sandboxA = app(InteractiveRepairSandbox::class);
        $sandboxB = app(InteractiveRepairSandbox::class);

        try {
            $sandboxA->prepareFromFiles(['app/UserA.php' => "<?php\n// A\n"], 101);
            $sandboxB->prepareFromFiles(['app/UserB.php' => "<?php\n// B\n"], 102);

            $pathA = $sandboxA->workspacePath();
            $pathB = $sandboxB->workspacePath();

            $this->assertNotNull($pathA);
            $this->assertNotNull($pathB);
            $this->assertNotSame($pathA, $pathB);
            $this->assertStringStartsWith($customRoot.'/sandbox-101-', $pathA);
            $this->assertStringStartsWith($customRoot.'/sandbox-102-', $pathB);
            $this->assertDirectoryDoesNotExist($staleDir);

            $this->assertFileExists($pathA.'/app/UserA.php');
            $this->assertFileDoesNotExist($pathA.'/app/UserB.php');
            $this->assertFileExists($pathB.'/app/UserB.php');
            $this->assertFileDoesNotExist($pathB.'/app/UserA.php');

            $sandboxA->cleanup();
            $this->assertDirectoryDoesNotExist($pathA);
            $this->assertDirectoryExists($pathB);
            $this->assertFileExists($pathB.'/app/UserB.php');
        } finally {
            $sandboxA->cleanup();
            $sandboxB->cleanup();
            @rmdir($customRoot);
        }
    }

    public function test_docker_sandbox_launches_isolated_containers_with_limits_and_network_none_http_check(): void
    {
        $imageSha = 'sha256:'.str_repeat('a', 64);
        $customRoot = sys_get_temp_dir().'/autoqa-docker-root-'.substr(md5((string) microtime(true)), 0, 8);
        mkdir($customRoot, 0755, true);

        config([
            'autoqa.sandbox_mode' => 'docker',
            'autoqa.sandbox_image' => 'autoqa-sandbox:local',
            'autoqa.sandbox_workspace_root' => $customRoot,
            'autoqa.sandbox_memory' => '2g',
            'autoqa.sandbox_cpus' => '1.5',
            'autoqa.sandbox_pids' => 256,
            'autoqa.sandbox_tmpfs_size' => '512m',
        ]);

        Process::fake(function ($process) use ($imageSha) {
            $cmd = is_array($process->command) ? $process->command : explode(' ', (string) $process->command);
            if (($cmd[0] ?? null) === 'docker' && ($cmd[1] ?? null) === 'image' && ($cmd[2] ?? null) === 'inspect') {
                return Process::result(output: $imageSha."\n", exitCode: 0);
            }
            if (($cmd[0] ?? null) === 'docker' && ($cmd[1] ?? null) === 'run' && in_array('/usr/local/bin/autoqa-http-check.mjs', $cmd, true)) {
                return Process::result(
                    output: json_encode([
                        'ok' => true,
                        'responses' => [[
                            'path' => '/',
                            'status' => 200,
                            'headers' => ['x-content-type-options' => 'nosniff'],
                            'title' => 'Containerized OK',
                            'body_excerpt' => 'OK',
                            'error' => null,
                        ]],
                        'error' => null,
                    ]),
                    exitCode: 0,
                );
            }

            return Process::result(output: "Tests: 4 passed\n", exitCode: 0);
        });

        $sandboxA = app(InteractiveRepairSandbox::class);
        $sandboxB = app(InteractiveRepairSandbox::class);

        try {
            $infoA = $sandboxA->prepareFromFiles(['artisan' => "#!/usr/bin/env php\n"], 201);
            $infoB = $sandboxB->prepareFromFiles(['artisan' => "#!/usr/bin/env php\n"], 202);

            $this->assertSame('docker', $infoA['mode']);
            $this->assertSame('docker', $infoB['mode']);

            // In Docker mode, generated .env uses the container mount path /workspace.
            $envA = file_get_contents((string) $sandboxA->workspacePath().'/.env');
            $this->assertIsString($envA);
            $this->assertStringContainsString('DB_DATABASE=/workspace/database/autoqa_sandbox.sqlite', $envA);

            $execA = $sandboxA->exec('php artisan test');
            $execB = $sandboxB->exec('php artisan test');
            $this->assertTrue($execA['ok']);
            $this->assertSame('docker', $execA['mode']);
            $this->assertTrue($execB['ok']);

            $smokeA = $sandboxA->httpSmokeCheck(['/']);
            $this->assertTrue($smokeA['ok']);
            $this->assertSame('docker', $smokeA['mode']);
            $this->assertSame(200, $smokeA['responses'][0]['status']);
            $this->assertSame('Containerized OK', $smokeA['responses'][0]['title']);

            Process::assertRan(function ($process) use ($sandboxA, $imageSha): bool {
                $cmd = is_array($process->command) ? $process->command : [];

                return ($cmd[0] ?? null) === 'docker'
                    && ($cmd[1] ?? null) === 'run'
                    && in_array('--memory', $cmd, true)
                    && in_array('2g', $cmd, true)
                    && in_array('--cpus', $cmd, true)
                    && in_array('1.5', $cmd, true)
                    && in_array('autoqa.run_id=201', $cmd, true)
                    && in_array('type=bind,source='.$sandboxA->workspacePath().',target=/workspace', $cmd, true)
                    && in_array($imageSha, $cmd, true);
            });

            Process::assertRan(function ($process) use ($sandboxB): bool {
                $cmd = is_array($process->command) ? $process->command : [];

                return ($cmd[0] ?? null) === 'docker'
                    && ($cmd[1] ?? null) === 'run'
                    && in_array('autoqa.run_id=202', $cmd, true)
                    && in_array('type=bind,source='.$sandboxB->workspacePath().',target=/workspace', $cmd, true);
            });

            Process::assertRan(function ($process): bool {
                $cmd = is_array($process->command) ? $process->command : [];

                return ($cmd[0] ?? null) === 'docker'
                    && ($cmd[1] ?? null) === 'run'
                    && in_array('--network', $cmd, true)
                    && in_array('none', $cmd, true)
                    && in_array('/usr/local/bin/autoqa-http-check.mjs', $cmd, true);
            });
        } finally {
            $sandboxA->cleanup();
            $sandboxB->cleanup();
            @rmdir($customRoot);
        }
    }

    public function test_fresh_sandbox_without_vendor_returns_actionable_composer_install_hint(): void
    {
        config(['autoqa.sandbox_mode' => 'local']);
        $sandbox = app(InteractiveRepairSandbox::class);

        try {
            $sandbox->prepareFromFiles([
                'composer.json' => '{"name":"demo/app","require":{"php":"^8.3"}}',
                'artisan' => "<?php\nrequire __DIR__.'/vendor/autoload.php';\n",
                'public/index.php' => "<?php\nrequire __DIR__.'/../vendor/autoload.php';\n",
            ], 303);

            $exec = $sandbox->exec('php artisan test', 30, null, 'digest-1');
            $this->assertFalse($exec['ok']);
            $this->assertArrayHasKey('hint', $exec);
            $this->assertStringContainsString('composer install', $exec['hint']);

            $smoke = $sandbox->httpSmokeCheck(['/'], 'digest-1');
            $this->assertFalse($smoke['ok']);
            $this->assertArrayHasKey('hint', $smoke);
            $this->assertStringContainsString('composer install', $smoke['hint']);
        } finally {
            $sandbox->cleanup();
        }
    }

    public function test_github_archive_snapshot_allows_configured_sandbox_workspace_root(): void
    {
        $this->skipWithoutPosixPaths();
        $customRoot = sys_get_temp_dir().'/autoqa-archive-root-'.substr(md5((string) microtime(true)), 0, 8);
        $runDir = $customRoot.'/sandbox-5-test';
        mkdir($runDir, 0755, true);
        config(['autoqa.sandbox_workspace_root' => $customRoot]);

        try {
            $github = app(GitHubAppClient::class);
            $sha = str_repeat('b', 40);

            // An unapproved directory outside storage/app/qa and sandbox_workspace_root must still fail immediately.
            try {
                $github->archiveSnapshot('https://github.com/acme/demo', $sha, sys_get_temp_dir().'/unapproved-'.uniqid().'.tar.gz');
                $this->fail('Expected unapproved snapshot root to throw InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            // A destination inside configured sandbox_workspace_root passes the path check (and proceeds to GitHub auth/download).
            try {
                $github->archiveSnapshot('https://github.com/acme/demo', $sha, $runDir.'/source.tar.gz');
                $this->fail('Expected downstream GitHub auth/config error after passing root check.');
            } catch (\RuntimeException $exception) {
                $this->assertStringNotContainsString('Create a new snapshot destination', $exception->getMessage());
            }
        } finally {
            @rmdir($runDir);
            @rmdir($customRoot);
        }
    }
}
