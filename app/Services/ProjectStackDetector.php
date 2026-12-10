<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Declarative, rule-based + manifest-introspecting stack detector.
 *
 * Inspects repository paths and manifests (package.json, composer.json,
 * pyproject.toml, requirements.txt, go.mod, Cargo.toml, Gemfile, HTML roots)
 * to synthesize an accurate StackProfile and dynamic sandbox workflow for ANY
 * web or backend project — without hardcoding a single framework into agent prompts.
 */
class ProjectStackDetector
{
    /**
     * Declarative JS/TS package -> framework descriptors.
     *
     * @var array<string, array{key: string, label: string, kind: 'meta'|'frontend'|'backend'|'test'|'lint'}>
     */
    private const JS_PACKAGES = [
        'next' => ['key' => 'nextjs', 'label' => 'Next.js', 'kind' => 'meta'],
        'nuxt' => ['key' => 'nuxt', 'label' => 'Nuxt', 'kind' => 'meta'],
        '@sveltejs/kit' => ['key' => 'sveltekit', 'label' => 'SvelteKit', 'kind' => 'meta'],
        '@remix-run/react' => ['key' => 'remix', 'label' => 'Remix', 'kind' => 'meta'],
        'astro' => ['key' => 'astro', 'label' => 'Astro', 'kind' => 'meta'],
        '@angular/core' => ['key' => 'angular', 'label' => 'Angular', 'kind' => 'frontend'],
        'react' => ['key' => 'react', 'label' => 'React', 'kind' => 'frontend'],
        'vue' => ['key' => 'vue', 'label' => 'Vue', 'kind' => 'frontend'],
        'svelte' => ['key' => 'svelte', 'label' => 'Svelte', 'kind' => 'frontend'],
        'solid-js' => ['key' => 'solid', 'label' => 'SolidJS', 'kind' => 'frontend'],
        'preact' => ['key' => 'preact', 'label' => 'Preact', 'kind' => 'frontend'],
        'vite' => ['key' => 'vite', 'label' => 'Vite', 'kind' => 'frontend'],
        'tailwindcss' => ['key' => 'tailwind', 'label' => 'Tailwind CSS', 'kind' => 'frontend'],
        'express' => ['key' => 'express', 'label' => 'Express', 'kind' => 'backend'],
        'fastify' => ['key' => 'fastify', 'label' => 'Fastify', 'kind' => 'backend'],
        'hono' => ['key' => 'hono', 'label' => 'Hono', 'kind' => 'backend'],
        '@nestjs/core' => ['key' => 'nestjs', 'label' => 'NestJS', 'kind' => 'backend'],
        'koa' => ['key' => 'koa', 'label' => 'Koa', 'kind' => 'backend'],
        'vitest' => ['key' => 'vitest', 'label' => 'Vitest', 'kind' => 'test'],
        'jest' => ['key' => 'jest', 'label' => 'Jest', 'kind' => 'test'],
        '@playwright/test' => ['key' => 'playwright', 'label' => 'Playwright', 'kind' => 'test'],
        'mocha' => ['key' => 'mocha', 'label' => 'Mocha', 'kind' => 'test'],
        'typescript' => ['key' => 'typescript', 'label' => 'TypeScript', 'kind' => 'lint'],
        'eslint' => ['key' => 'eslint', 'label' => 'ESLint', 'kind' => 'lint'],
        '@biomejs/biome' => ['key' => 'biome', 'label' => 'Biome', 'kind' => 'lint'],
    ];

    /**
     * Declarative PHP package -> framework descriptors.
     *
     * @var array<string, array{key: string, label: string, kind: 'meta'|'frontend'|'backend'|'test'|'lint'}>
     */
    private const PHP_PACKAGES = [
        'laravel/framework' => ['key' => 'laravel', 'label' => 'Laravel', 'kind' => 'meta'],
        'livewire/livewire' => ['key' => 'livewire', 'label' => 'Livewire', 'kind' => 'frontend'],
        'inertiajs/inertia-laravel' => ['key' => 'inertia', 'label' => 'Inertia', 'kind' => 'frontend'],
        'symfony/framework-bundle' => ['key' => 'symfony', 'label' => 'Symfony', 'kind' => 'meta'],
        'slim/slim' => ['key' => 'slim', 'label' => 'Slim', 'kind' => 'backend'],
        'pestphp/pest' => ['key' => 'pest', 'label' => 'Pest', 'kind' => 'test'],
        'phpunit/phpunit' => ['key' => 'phpunit', 'label' => 'PHPUnit', 'kind' => 'test'],
        'laravel/pint' => ['key' => 'pint', 'label' => 'Laravel Pint', 'kind' => 'lint'],
        'phpstan/phpstan' => ['key' => 'phpstan', 'label' => 'PHPStan', 'kind' => 'lint'],
    ];

    /**
     * Declarative Python dependency patterns -> framework descriptors.
     *
     * @var array<string, array{key: string, label: string}>
     */
    private const PYTHON_PACKAGES = [
        'django' => ['key' => 'django', 'label' => 'Django'],
        'fastapi' => ['key' => 'fastapi', 'label' => 'FastAPI'],
        'flask' => ['key' => 'flask', 'label' => 'Flask'],
        'starlette' => ['key' => 'starlette', 'label' => 'Starlette'],
        'pytest' => ['key' => 'pytest', 'label' => 'pytest'],
        'ruff' => ['key' => 'ruff', 'label' => 'Ruff'],
    ];

    /**
     * Inspect a repository file tree and optional manifest contents to build a StackProfile.
     *
     * @param  list<string>  $treePaths
     * @param  array<string, string>  $manifestContents
     * @return array<string, mixed>
     */
    public function detect(array $treePaths, array $manifestContents = []): array
    {
        $pathSet = array_fill_keys($treePaths, true);
        $lowerPaths = array_map('strtolower', $treePaths);

        $ecosystems = [];
        $frameworks = [];
        $packageManagers = [];
        $detectedScripts = [];
        $installCommands = [];
        $upgradeGuidance = [];
        $auditCommands = [];
        $lintCommands = [];
        $buildCommands = [];
        $testCommands = [];
        $httpPrereqs = [];
        $httpStrategy = 'auto';
        $testConvention = 'Follow the repository\'s existing test file convention';

        $packageJson = $this->decodeJson($manifestContents['package.json'] ?? null);
        $composerJson = $this->decodeJson($manifestContents['composer.json'] ?? null);
        $pyproject = $manifestContents['pyproject.toml'] ?? '';
        $requirements = $manifestContents['requirements.txt'] ?? '';

        $hasPhp = isset($pathSet['composer.json'])
            || isset($pathSet['artisan'])
            || $this->hasExtension($lowerPaths, '.php');
        $hasNode = isset($pathSet['package.json'])
            || $this->hasAnyPrefix($treePaths, ['next.config.', 'nuxt.config.', 'vite.config.', 'svelte.config.', 'astro.config.', 'angular.json']);
        $hasPython = isset($pathSet['pyproject.toml'])
            || isset($pathSet['requirements.txt'])
            || isset($pathSet['manage.py'])
            || $this->hasExtension($lowerPaths, '.py');
        $hasGo = isset($pathSet['go.mod']);
        $hasRust = isset($pathSet['Cargo.toml']);
        $hasRuby = isset($pathSet['Gemfile']);
        $hasHtmlRoot = isset($pathSet['index.html'])
            || isset($pathSet['public/index.html'])
            || isset($pathSet['src/index.html'])
            || $this->hasExtension($lowerPaths, '.html');

        // 1. PHP Ecosystem
        if ($hasPhp) {
            $ecosystems[] = 'php';
            $phpDeps = $this->mergeDeps($composerJson, ['require', 'require-dev']);
            foreach (self::PHP_PACKAGES as $pkg => $meta) {
                if (array_key_exists($pkg, $phpDeps)) {
                    $ecosystems[] = $meta['key'];
                    $frameworks[] = $meta['label'].$this->shortVersion($phpDeps[$pkg]);
                }
            }
            if (isset($pathSet['artisan']) && ! in_array('laravel', $ecosystems, true)) {
                $ecosystems[] = 'laravel';
                $frameworks[] = 'Laravel';
            }
            if (isset($pathSet['composer.json'])) {
                $packageManagers[] = [
                    'manager' => 'composer',
                    'lockfile' => isset($pathSet['composer.lock']) ? 'composer.lock' : null,
                    'dependency_dir' => 'vendor',
                    'install_command' => 'composer install',
                    'upgrade_example' => 'composer update <vendor/package> --with-all-dependencies',
                    'audit_command' => 'composer audit',
                ];
                $installCommands[] = 'composer install';
                $upgradeGuidance[] = 'For PHP/Composer CVEs: update version constraints in composer.json if needed, run `composer update <package> --with-all-dependencies` (auto-captures composer.lock), then run `composer audit`.';
                $auditCommands[] = 'composer audit';
                $httpPrereqs[] = 'composer install';
            }
            $composerScripts = is_array($composerJson['scripts'] ?? null) ? $composerJson['scripts'] : [];
            if ($composerScripts !== []) {
                $detectedScripts['composer'] = $this->summarizeScripts($composerScripts);
            }
            $lintCommands[] = 'php -l <modified-file.php>';
            if (in_array('pint', $ecosystems, true)) {
                $lintCommands[] = 'vendor/bin/pint --test';
            }
            if (isset($pathSet['artisan'])) {
                $testCommands[] = 'php artisan test';
                $testConvention = 'tests/Feature/*Test.php (PHPUnit / Pest)';
                $httpStrategy = 'php_builtin';
            } elseif (in_array('pest', $ecosystems, true)) {
                $testCommands[] = 'vendor/bin/pest';
                $testConvention = 'tests/Feature/*Test.php or tests/Unit/*Test.php';
                $httpStrategy = 'php_builtin';
            } elseif (in_array('phpunit', $ecosystems, true) || isset($pathSet['phpunit.xml']) || isset($pathSet['phpunit.xml.dist'])) {
                $testCommands[] = 'vendor/bin/phpunit';
                $testConvention = 'tests/Feature/*Test.php or tests/Unit/*Test.php';
                $httpStrategy = 'php_builtin';
            } else {
                $httpStrategy = 'php_builtin';
            }
        }

        // 2. JavaScript / TypeScript / Node / React / Next.js / Vue / Nuxt / Svelte / Astro / Angular
        if ($hasNode) {
            $ecosystems[] = 'node';
            $jsDeps = $this->mergeDeps($packageJson, ['dependencies', 'devDependencies']);
            $scripts = is_array($packageJson['scripts'] ?? null) ? $packageJson['scripts'] : [];
            if ($scripts !== []) {
                $detectedScripts['node'] = $this->summarizeScripts($scripts);
            }

            foreach (self::JS_PACKAGES as $pkg => $meta) {
                if (array_key_exists($pkg, $jsDeps)) {
                    $ecosystems[] = $meta['key'];
                    if (in_array($meta['kind'], ['meta', 'frontend', 'backend'], true) || $meta['key'] === 'typescript') {
                        $frameworks[] = $meta['label'].$this->shortVersion($jsDeps[$pkg]);
                    }
                }
            }
            if (isset($pathSet['tsconfig.json']) && ! in_array('typescript', $ecosystems, true)) {
                $ecosystems[] = 'typescript';
                $frameworks[] = 'TypeScript';
            }

            // Detect package manager from lockfiles or packageManager field.
            $pm = $this->detectNodePackageManager($pathSet, $packageJson);
            $runPrefix = match ($pm['manager']) {
                'pnpm' => 'pnpm run',
                'yarn' => 'yarn',
                default => 'npm run',
            };
            $packageManagers[] = $pm;
            $installCommands[] = $pm['install_command'];
            $upgradeGuidance[] = "For JS/Node CVEs: update version constraints in package.json if needed, run `{$pm['upgrade_example']}` (auto-captures {$pm['lockfile']}), then run `{$pm['audit_command']}`.";
            if ($pm['audit_command'] !== null) {
                $auditCommands[] = $pm['audit_command'];
            }

            // Dynamically inspect package.json scripts — works for ANY JS framework, even future ones!
            if (isset($scripts['typecheck'])) {
                $lintCommands[] = "{$runPrefix} typecheck";
            } elseif (isset($scripts['type-check'])) {
                $lintCommands[] = "{$runPrefix} type-check";
            } elseif (in_array('typescript', $ecosystems, true)) {
                $lintCommands[] = 'npx tsc --noEmit';
            }

            if (isset($scripts['lint'])) {
                $lintCommands[] = "{$runPrefix} lint";
            } elseif (in_array('biome', $ecosystems, true)) {
                $lintCommands[] = 'npx biome check .';
            } elseif (in_array('eslint', $ecosystems, true)) {
                $lintCommands[] = 'npx eslint .';
            }

            if (isset($scripts['build'])) {
                $buildCommands[] = "{$runPrefix} build";
            }

            if (isset($scripts['test'])) {
                $testCommands[] = $pm['manager'] === 'npm' ? 'npm test' : "{$pm['manager']} test";
            } elseif (isset($scripts['test:unit'])) {
                $testCommands[] = "{$runPrefix} test:unit";
            } elseif (in_array('vitest', $ecosystems, true)) {
                $testCommands[] = 'npx vitest run';
            } elseif (in_array('jest', $ecosystems, true)) {
                $testCommands[] = 'npx jest';
            }

            if (! $hasPhp) {
                $ext = in_array('typescript', $ecosystems, true)
                    ? (in_array('react', $ecosystems, true) || in_array('nextjs', $ecosystems, true) ? 'test.tsx / test.ts' : 'test.ts')
                    : (in_array('react', $ecosystems, true) || in_array('nextjs', $ecosystems, true) ? 'test.jsx / test.js' : 'test.js');
                $testConvention = "tests/*.{$ext} or __tests__/*.{$ext} or src/**/*.{$ext}";

                $httpPrereqs[] = $pm['install_command'];
                if (isset($scripts['build'])) {
                    $httpPrereqs[] = "{$runPrefix} build";
                }
                if (isset($scripts['preview'])) {
                    $httpStrategy = 'node_preview';
                } elseif (isset($scripts['start'])) {
                    $httpStrategy = 'node_start';
                } elseif (isset($scripts['build']) || $hasHtmlRoot) {
                    $httpStrategy = 'static_html';
                } else {
                    $httpStrategy = 'node_start';
                }
            }
        }

        // 3. Python Ecosystem (Django, FastAPI, Flask, etc.)
        if ($hasPython) {
            $ecosystems[] = 'python';
            $pyBlob = strtolower($pyproject."\n".$requirements);
            foreach (self::PYTHON_PACKAGES as $pkg => $meta) {
                if (preg_match('/\b'.preg_quote($pkg, '/').'\b/', $pyBlob) === 1) {
                    $ecosystems[] = $meta['key'];
                    if (in_array($meta['key'], ['django', 'fastapi', 'flask', 'starlette'], true)) {
                        $frameworks[] = $meta['label'];
                    }
                }
            }
            if (isset($pathSet['manage.py']) && ! in_array('django', $ecosystems, true)) {
                $ecosystems[] = 'django';
                $frameworks[] = 'Django';
            }
            if (isset($pathSet['requirements.txt'])) {
                $packageManagers[] = [
                    'manager' => 'pip',
                    'lockfile' => 'requirements.txt',
                    'dependency_dir' => '.venv',
                    'install_command' => 'pip install -r requirements.txt',
                    'upgrade_example' => 'Update version pin in requirements.txt and run `pip install -r requirements.txt`',
                    'audit_command' => null,
                ];
                $installCommands[] = 'pip install -r requirements.txt';
            }
            $lintCommands[] = 'python3 -m py_compile <modified-file.py>';
            if (in_array('ruff', $ecosystems, true)) {
                $lintCommands[] = 'ruff check .';
            }
            if (isset($pathSet['manage.py'])) {
                $testCommands[] = 'python3 manage.py test';
                $httpStrategy = $httpStrategy === 'auto' ? 'python_wsgi' : $httpStrategy;
            } else {
                $testCommands[] = 'pytest';
                if ($httpStrategy === 'auto') {
                    $httpStrategy = 'python_wsgi';
                }
            }
            if (! $hasPhp && ! $hasNode) {
                $testConvention = 'tests/test_*.py (pytest / unittest)';
            }
        }

        // 4. Go / Rust / Ruby
        if ($hasGo) {
            $ecosystems[] = 'go';
            $frameworks[] = 'Go';
            $lintCommands[] = 'go vet ./...';
            $testCommands[] = 'go test ./...';
            if (! $hasPhp && ! $hasNode && ! $hasPython) {
                $testConvention = '*_test.go (go test)';
            }
        }
        if ($hasRust) {
            $ecosystems[] = 'rust';
            $frameworks[] = 'Rust';
            $lintCommands[] = 'cargo check';
            $testCommands[] = 'cargo test';
        }
        if ($hasRuby) {
            $ecosystems[] = 'ruby';
            $frameworks[] = isset($pathSet['bin/rails']) ? 'Ruby on Rails' : 'Ruby';
            $testCommands[] = 'bundle exec rspec';
        }

        // 5. Plain HTML / CSS / JS Static Site (no backend/bundler manifest!)
        $isPlainStatic = ! $hasPhp && ! $hasNode && ! $hasPython && ! $hasGo && ! $hasRust && ! $hasRuby && $hasHtmlRoot;
        if ($isPlainStatic) {
            $ecosystems[] = 'static_html';
            $frameworks[] = 'Plain HTML / CSS / JavaScript';
            if ($this->hasExtension($lowerPaths, '.js') || $this->hasExtension($lowerPaths, '.mjs')) {
                $lintCommands[] = 'node --check <modified-file.js>';
            }
            $httpStrategy = 'static_html';
            $testConvention = 'No test runner required — verify JS syntax via `node --check <file.js>` and rendered pages/headers via `sandbox_http_check`.';
        }

        $ecosystems = array_values(array_unique($ecosystems));
        $frameworks = array_values(array_unique($frameworks));

        $primaryStack = $frameworks !== []
            ? implode(' + ', array_slice($frameworks, 0, 5))
            : ($ecosystems !== [] ? implode(' / ', $ecosystems) : 'Generic Web Application');

        return [
            'primary_stack' => $primaryStack,
            'ecosystems' => $ecosystems,
            'frameworks' => $frameworks,
            'package_managers' => $packageManagers,
            'detected_scripts' => $detectedScripts,
            'workflow' => [
                'needs_dependency_install' => $installCommands !== [],
                'install_commands' => array_values(array_unique($installCommands)),
                'upgrade_guidance' => $upgradeGuidance,
                'audit_commands' => array_values(array_unique($auditCommands)),
                'lint_typecheck_commands' => array_values(array_unique($lintCommands)),
                'build_commands' => array_values(array_unique($buildCommands)),
                'test_commands' => array_values(array_unique($testCommands)),
                'http_preview_strategy' => $httpStrategy,
                'http_preview_prerequisites' => array_values(array_unique($httpPrereqs)),
                'test_file_convention' => $testConvention,
            ],
        ];
    }

    /**
     * Render a concise, dynamically generated Stack & Sandbox Playbook string for agent prompts.
     *
     * @param  array<string, mixed>  $profile
     */
    public function formatPlaybook(array $profile): string
    {
        $wf = is_array($profile['workflow'] ?? null) ? $profile['workflow'] : [];
        $lines = [
            'Detected stack: '.($profile['primary_stack'] ?? 'Web Application'),
        ];

        $scripts = $profile['detected_scripts'] ?? [];
        if (is_array($scripts) && $scripts !== []) {
            $scriptParts = [];
            foreach ($scripts as $eco => $map) {
                if (is_array($map) && $map !== []) {
                    $pairs = [];
                    foreach ($map as $name => $cmd) {
                        $pairs[] = "{$name} => `{$cmd}`";
                    }
                    $scriptParts[] = "{$eco}: ".implode(', ', $pairs);
                }
            }
            if ($scriptParts !== []) {
                $lines[] = 'Manifest scripts discovered: '.implode(' | ', $scriptParts);
            }
        }

        if (($wf['needs_dependency_install'] ?? false) === true && ($wf['install_commands'] ?? []) !== []) {
            $lines[] = 'Fresh sandbox snapshot dependency setup (run FIRST before tests/builds): '.implode(' ; ', $wf['install_commands']);
        } else {
            $lines[] = 'Dependency setup: No package install required (static / zero-dependency project) — go straight to editing, syntax checks, and `sandbox_http_check`.';
        }

        foreach ((array) ($wf['upgrade_guidance'] ?? []) as $guide) {
            $lines[] = 'Dependency CVE upgrades: '.$guide;
        }
        if (($wf['lint_typecheck_commands'] ?? []) !== []) {
            $lines[] = 'Syntax / lint / typecheck commands: '.implode(' | ', $wf['lint_typecheck_commands']);
        }
        if (($wf['build_commands'] ?? []) !== []) {
            $lines[] = 'Build commands: '.implode(' | ', $wf['build_commands']);
        }
        if (($wf['test_commands'] ?? []) !== []) {
            $lines[] = 'Test suite commands: '.implode(' | ', $wf['test_commands']);
        }
        if (is_string($wf['test_file_convention'] ?? null) && $wf['test_file_convention'] !== '') {
            $lines[] = 'Regression test path convention: '.$wf['test_file_convention'];
        }
        $httpPrereqs = (array) ($wf['http_preview_prerequisites'] ?? []);
        $httpNote = $httpPrereqs !== []
            ? 'Run '.implode(' -> ', $httpPrereqs).' first, then call `sandbox_http_check` on key routes.'
            : 'Call `sandbox_http_check` directly on key HTML/web routes (e.g. ["/", "/about.html"]) to verify HTTP status, markup, and headers.';
        $lines[] = 'Live HTTP smoke check (strategy: '.($wf['http_preview_strategy'] ?? 'auto').'): '.$httpNote;

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, true>  $pathSet
     * @param  array<string, mixed>|null  $packageJson
     * @return array{manager: string, lockfile: string, dependency_dir: string, install_command: string, upgrade_example: string, audit_command: ?string}
     */
    private function detectNodePackageManager(array $pathSet, ?array $packageJson): array
    {
        $declared = strtolower((string) ($packageJson['packageManager'] ?? ''));
        if (isset($pathSet['pnpm-lock.yaml']) || str_starts_with($declared, 'pnpm@')) {
            return [
                'manager' => 'pnpm',
                'lockfile' => 'pnpm-lock.yaml',
                'dependency_dir' => 'node_modules',
                'install_command' => 'pnpm install --frozen-lockfile',
                'upgrade_example' => 'pnpm update <package>',
                'audit_command' => 'pnpm audit',
            ];
        }
        if (isset($pathSet['yarn.lock']) || str_starts_with($declared, 'yarn@')) {
            return [
                'manager' => 'yarn',
                'lockfile' => 'yarn.lock',
                'dependency_dir' => 'node_modules',
                'install_command' => 'yarn install --frozen-lockfile',
                'upgrade_example' => 'yarn upgrade <package>',
                'audit_command' => 'yarn audit',
            ];
        }

        return [
            'manager' => 'npm',
            'lockfile' => 'package-lock.json',
            'dependency_dir' => 'node_modules',
            'install_command' => isset($pathSet['package-lock.json']) ? 'npm ci' : 'npm install',
            'upgrade_example' => 'npm install <package>@latest',
            'audit_command' => 'npm audit',
        ];
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(?string $raw): ?array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>|null  $manifest
     * @param  list<string>  $sections
     * @return array<string, string>
     */
    private function mergeDeps(?array $manifest, array $sections): array
    {
        if ($manifest === null) {
            return [];
        }
        $deps = [];
        foreach ($sections as $section) {
            if (! is_array($manifest[$section] ?? null)) {
                continue;
            }
            foreach ($manifest[$section] as $name => $constraint) {
                if (is_string($name) && is_string($constraint)) {
                    $deps[$name] = $constraint;
                }
            }
        }

        return $deps;
    }

    private function shortVersion(string $constraint): string
    {
        if (preg_match('/([0-9]+(?:\.[0-9]+){0,2})/', $constraint, $match) === 1) {
            return ' '.$match[1];
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $scripts
     * @return array<string, string>
     */
    private function summarizeScripts(array $scripts): array
    {
        $summary = [];
        foreach (array_slice($scripts, 0, 14, true) as $name => $cmd) {
            if (! is_string($name)) {
                continue;
            }
            if (is_string($cmd)) {
                $summary[$name] = mb_substr(trim($cmd), 0, 120);
            } elseif (is_array($cmd)) {
                $parts = array_filter($cmd, 'is_string');
                if ($parts !== []) {
                    $summary[$name] = mb_substr(implode(' && ', $parts), 0, 120);
                }
            }
        }

        return $summary;
    }

    /** @param list<string> $lowerPaths */
    private function hasExtension(array $lowerPaths, string $ext): bool
    {
        foreach ($lowerPaths as $path) {
            if (str_ends_with($path, $ext)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $prefixes
     */
    private function hasAnyPrefix(array $paths, array $prefixes): bool
    {
        foreach ($paths as $path) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
