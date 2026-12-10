<?php

namespace Tests\Feature;

use App\Services\GuidedProjectSource;
use App\Services\InteractiveRepairSandbox;
use App\Services\PatchPolicy;
use App\Services\ProjectStackDetector;
use InvalidArgumentException;
use Tests\TestCase;

class MultiStackSupportTest extends TestCase
{
    public function test_stack_detector_adapts_dynamically_to_plain_html_react_nextjs_node_python_and_custom_frameworks(): void
    {
        $detector = app(ProjectStackDetector::class);

        // 1. Plain HTML / CSS / JS static site (zero dependency install!)
        $htmlProfile = $detector->detect(['index.html', 'about.html', 'css/style.css', 'js/app.js']);
        $this->assertContains('static_html', $htmlProfile['ecosystems']);
        $this->assertFalse($htmlProfile['workflow']['needs_dependency_install']);
        $this->assertSame('static_html', $htmlProfile['workflow']['http_preview_strategy']);
        $this->assertContains('node --check <modified-file.js>', $htmlProfile['workflow']['lint_typecheck_commands']);
        $htmlPlaybook = $detector->formatPlaybook($htmlProfile);
        $this->assertStringContainsString('No package install required', $htmlPlaybook);

        // 2. Next.js + React + TypeScript + npm
        $nextManifest = json_encode([
            'dependencies' => ['next' => '^15.1.0', 'react' => '^19.0.0'],
            'devDependencies' => ['typescript' => '^5.7.0', 'vitest' => '^3.0.0', 'eslint' => '^9.0.0'],
            'scripts' => [
                'dev' => 'next dev',
                'build' => 'next build',
                'start' => 'next start',
                'lint' => 'next lint',
                'test' => 'vitest run',
            ],
        ]);
        $nextProfile = $detector->detect(
            ['package.json', 'package-lock.json', 'next.config.mjs', 'tsconfig.json', 'app/layout.tsx', 'app/page.tsx'],
            ['package.json' => (string) $nextManifest],
        );
        $this->assertContains('nextjs', $nextProfile['ecosystems']);
        $this->assertContains('react', $nextProfile['ecosystems']);
        $this->assertContains('typescript', $nextProfile['ecosystems']);
        $this->assertSame(['npm ci'], $nextProfile['workflow']['install_commands']);
        $this->assertSame(['npm run build'], $nextProfile['workflow']['build_commands']);
        $this->assertSame(['npm test'], $nextProfile['workflow']['test_commands']);
        $this->assertSame('node_start', $nextProfile['workflow']['http_preview_strategy']);
        $this->assertSame(['npm ci', 'npm run build'], $nextProfile['workflow']['http_preview_prerequisites']);

        // 3. Vite + React + pnpm
        $viteManifest = json_encode([
            'dependencies' => ['react' => '^18.3.0'],
            'devDependencies' => ['vite' => '^6.0.0', 'vitest' => '^2.1.0'],
            'scripts' => ['build' => 'vite build', 'preview' => 'vite preview', 'test' => 'vitest run'],
        ]);
        $viteProfile = $detector->detect(
            ['package.json', 'pnpm-lock.yaml', 'vite.config.ts', 'index.html', 'src/App.tsx', 'src/main.tsx'],
            ['package.json' => (string) $viteManifest],
        );
        $this->assertContains('vite', $viteProfile['ecosystems']);
        $this->assertSame(['pnpm install --frozen-lockfile'], $viteProfile['workflow']['install_commands']);
        $this->assertSame('node_preview', $viteProfile['workflow']['http_preview_strategy']);

        // 4. Python + Django
        $djangoProfile = $detector->detect(
            ['manage.py', 'requirements.txt', 'app/views.py', 'templates/index.html'],
            ['requirements.txt' => "Django==5.1.0\npytest==8.3.0\n"],
        );
        $this->assertContains('python', $djangoProfile['ecosystems']);
        $this->assertContains('django', $djangoProfile['ecosystems']);
        $this->assertSame(['pip install -r requirements.txt'], $djangoProfile['workflow']['install_commands']);
        $this->assertSame(['python3 manage.py test'], $djangoProfile['workflow']['test_commands']);

        // 5. Unknown future JS framework — dynamically introspected from package.json scripts!
        $futureManifest = json_encode([
            'dependencies' => ['future-web-2030' => '^1.0.0'],
            'scripts' => [
                'typecheck' => 'future-tc',
                'lint' => 'future-lint',
                'build' => 'future-build',
                'test:unit' => 'future-test',
                'preview' => 'future-preview',
            ],
        ]);
        $futureProfile = $detector->detect(
            ['package.json', 'yarn.lock', 'src/index.ts'],
            ['package.json' => (string) $futureManifest],
        );
        $this->assertSame(['yarn install --frozen-lockfile'], $futureProfile['workflow']['install_commands']);
        $this->assertContains('yarn typecheck', $futureProfile['workflow']['lint_typecheck_commands']);
        $this->assertContains('yarn lint', $futureProfile['workflow']['lint_typecheck_commands']);
        $this->assertSame(['yarn build'], $futureProfile['workflow']['build_commands']);
        $this->assertSame(['yarn test:unit'], $futureProfile['workflow']['test_commands']);
        $this->assertSame('node_preview', $futureProfile['workflow']['http_preview_strategy']);
    }

    public function test_source_and_patch_policy_support_plain_html_react_nextjs_python_and_go_while_blocking_secrets(): void
    {
        $policy = new PatchPolicy;

        // Plain HTML site proposal (no PHPUnit test required in candidate mode)
        $policy->validateProposal([
            'index.html' => '<!doctype html><html><head><title>Home</title></head><body><h1>Fixed</h1></body></html>',
            'css/style.css' => 'body { color: #111; }',
            'js/app.js' => 'console.log("ok");',
        ], ['index.html' => 'old']);

        // Vite / React / TypeScript proposal with new TSX test
        $policy->validateProposal([
            'package.json' => '{"dependencies":{"react":"^19.0.0"}}',
            'vite.config.ts' => 'export default {};',
            'src/App.tsx' => 'export default function App() { return <main>OK</main>; }',
            'src/App.test.tsx' => 'import { test } from "vitest"; test("ok", () => {});',
        ], ['src/App.tsx' => 'old']);

        // Next.js proposal with next.config.mjs security headers + test
        $policy->validateProposal([
            'next.config.mjs' => 'export default { async headers() { return []; } };',
            'app/page.tsx' => 'export default function Page() { return <main>Home</main>; }',
            'tests/home.test.ts' => 'test("renders", () => {});',
        ], ['app/page.tsx' => 'old']);

        // Python proposal with pytest file
        $policy->validateProposal([
            'app.py' => 'def handler(): return 200',
            'tests/test_app.py' => 'def test_handler(): assert True',
        ], ['app.py' => 'old']);

        // Go proposal with go test file
        $policy->validateProposal([
            'main.go' => 'package main',
            'main_test.go' => 'package main',
        ], ['main.go' => 'old']);

        // Security boundaries MUST remain strictly blocked across all stacks!
        foreach ([
            '.env',
            '.env.local',
            '.github/workflows/deploy.yml',
            'Dockerfile',
            'compose.yml',
            'public/index.php',
            'node_modules/react/index.js',
            '.next/server/app.js',
            'secrets/api.key',
            'certs/server.pem',
        ] as $blocked) {
            $this->assertFalse(GuidedProjectSource::supports($blocked), "Expected '{$blocked}' to be blocked.");
        }
    }

    public function test_sandbox_executes_plain_html_and_node_checks_and_boots_static_http_smoke_check(): void
    {
        config(['autoqa.sandbox_mode' => 'local']);
        $sandbox = app(InteractiveRepairSandbox::class);

        // Verify multi-stack command allowlist & safety boundaries.
        $this->assertSame(['pnpm', 'run', 'build'], $sandbox->parseAndValidateCommand('pnpm run build'));
        $this->assertSame(['yarn', 'test'], $sandbox->parseAndValidateCommand('yarn test'));
        $this->assertSame(['node', '--check', 'js/app.js'], $sandbox->parseAndValidateCommand('node --check js/app.js'));
        $this->assertSame(['node', '--test', 'tests/app.test.mjs'], $sandbox->parseAndValidateCommand('node --test tests/app.test.mjs'));
        $this->assertSame(['npx', 'next', 'lint'], $sandbox->parseAndValidateCommand('npx next lint'));
        $this->assertSame(['python3', '-m', 'py_compile', 'app.py'], $sandbox->parseAndValidateCommand('python3 -m py_compile app.py'));
        $this->assertSame(['go', 'vet', './...'], $sandbox->parseAndValidateCommand('go vet ./...'));
        $this->assertSame(['cargo', 'clippy'], $sandbox->parseAndValidateCommand('cargo clippy'));

        foreach (['node -e "process.exit(1)"', 'python3 -c "import os"', 'bash -c ls', 'curl https://evil.test'] as $unsafe) {
            try {
                $sandbox->parseAndValidateCommand($unsafe);
                $this->fail("Expected unsafe command to be rejected: {$unsafe}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // End-to-end live Plain HTML/CSS/JS + Node built-in test runner verification!
        try {
            $sandbox->prepareFromFiles([
                'index.html' => '<!doctype html><html><head><title>Plain HTML Home</title></head><body><h1>Welcome</h1><script src="/js/app.js"></script></body></html>',
                'about.html' => '<!doctype html><html><head><title>About Us</title></head><body><p>Static page</p></body></html>',
                'js/app.js' => "export function add(a, b) { return a + b; }\n",
                'tests/app.test.mjs' => "import test from 'node:test'; import assert from 'node:assert/strict'; test('math works', () => assert.equal(2 + 2, 4));\n",
            ], 505);

            $syntax = $sandbox->exec('node --check js/app.js');
            $this->assertTrue($syntax['ok']);

            $nodeTest = $sandbox->exec('node --test tests/app.test.mjs');
            $this->assertTrue($nodeTest['ok']);

            $smoke = $sandbox->httpSmokeCheck(['/', '/about.html']);
            $this->assertTrue($smoke['ok']);
            $this->assertSame('static_html', $smoke['runtime'] ?? null);
            $this->assertSame(200, $smoke['responses'][0]['status']);
            $this->assertSame('Plain HTML Home', $smoke['responses'][0]['title']);
            $this->assertSame(200, $smoke['responses'][1]['status']);
            $this->assertSame('About Us', $smoke['responses'][1]['title']);
        } finally {
            $sandbox->cleanup();
        }
    }
}
