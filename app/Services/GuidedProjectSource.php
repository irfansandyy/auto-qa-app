<?php

namespace App\Services;

use App\Models\QaRun;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class GuidedProjectSource
{
    private const ROOT_MANIFESTS = [
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
        'yarn.lock',
        'pnpm-lock.yaml',
        'bun.lock',
        'requirements.txt',
        'pyproject.toml',
        'poetry.lock',
        'Pipfile',
        'Pipfile.lock',
        'go.mod',
        'go.sum',
        'Cargo.toml',
        'Cargo.lock',
        'Gemfile',
        'Gemfile.lock',
        'phpunit.xml',
        'phpunit.xml.dist',
        'vitest.config.js',
        'vitest.config.ts',
        'vitest.config.mjs',
        'jest.config.js',
        'jest.config.ts',
        'jest.config.cjs',
        'jest.config.mjs',
        'playwright.config.js',
        'playwright.config.ts',
        'pytest.ini',
        'mypy.ini',
        'vite.config.js',
        'vite.config.ts',
        'vite.config.mjs',
        'tsconfig.json',
        'jsconfig.json',
        'angular.json',
        'tailwind.config.js',
        'tailwind.config.ts',
        'tailwind.config.cjs',
        'tailwind.config.mjs',
        'postcss.config.js',
        'postcss.config.cjs',
        'postcss.config.mjs',
        'eslint.config.js',
        'eslint.config.mjs',
        'eslint.config.ts',
        'biome.json',
        'next.config.js',
        'next.config.mjs',
        'next.config.ts',
        'nuxt.config.ts',
        'nuxt.config.js',
        'svelte.config.js',
        'svelte.config.ts',
        'astro.config.mjs',
        'astro.config.ts',
        'astro.config.js',
        'remix.config.js',
        'vercel.json',
        'netlify.toml',
        'robots.txt',
        'manifest.json',
    ];

    private const LOCKFILE_NAMES = [
        'composer.lock',
        'package-lock.json',
        'yarn.lock',
        'pnpm-lock.yaml',
        'bun.lock',
        'poetry.lock',
        'Pipfile.lock',
        'go.sum',
        'Cargo.lock',
        'Gemfile.lock',
    ];

    private const BLOCKED_SEGMENTS = [
        '.', '..', '.git', '.aws', '.ssh', '.github',
        'vendor', 'node_modules', 'storage',
        '.next', '.nuxt', '.svelte-kit', '.astro', '.vercel', '.netlify',
        '.venv', 'venv', '__pycache__', '.pytest_cache', '.mypy_cache',
        'dist', 'build', 'out', 'coverage', 'target',
        'secrets', 'credentials', 'private_keys', 'private-keys',
    ];

    private const ALLOWED_SOURCE_EXTENSIONS = [
        'html', 'htm', 'css', 'scss', 'sass', 'less',
        'js', 'jsx', 'ts', 'tsx', 'mjs', 'cjs',
        'vue', 'svelte', 'astro', 'svg', 'webmanifest',
        'php', 'twig', 'py', 'rb', 'erb', 'go', 'rs',
        'java', 'kt', 'cs', 'ex', 'exs', 'heex', 'sql',
        'json', 'toml', 'xml', 'txt', 'md', 'htaccess',
    ];

    public function __construct(private GitHubAppClient $github, private RepositoryAccess $access) {}

    public function load(QaRun $run, array $reference, array $page, string $guidance): array
    {
        $sha = $reference['sha'] ?? null;
        $project = $run->project;
        if (! is_string($sha) || blank($project->repository_url)) {
            return [];
        }
        try {
            $this->access->assertAllowed($project->user, $project->repository_url);
            $tree = $this->github->repositoryTree($project->repository_url, $sha);
            $paths = self::rank($tree, ($page['url'] ?? '').' '.($page['title'] ?? '').' '.$guidance);
            $files = $this->github->readFiles($project->repository_url, $sha, array_slice($paths, 0, 14));
        } catch (AuthorizationException|InvalidArgumentException|RuntimeException) {
            return ['status' => 'unavailable'];
        }

        $excerpts = [];
        $totalChars = 0;
        $manifests = [];
        foreach ($files as $path => $content) {
            if (in_array($path, ['package.json', 'composer.json', 'pyproject.toml', 'requirements.txt'], true)) {
                $manifests[$path] = $content;
            }
            if (self::isLockfile($path)) {
                continue;
            }
            $slice = mb_substr($content, 0, 12_000);
            if ($totalChars + mb_strlen($slice) > 140_000) {
                break;
            }
            $excerpts[$path] = $slice;
            $totalChars += mb_strlen($slice);
        }

        $stackProfile = app(ProjectStackDetector::class)->detect(array_column($tree, 'path'), $manifests);

        return [
            'status' => $excerpts === [] ? 'empty' : 'read',
            'revision' => $sha,
            'revision_source' => $reference['origin'] ?? null,
            'stack_profile' => $stackProfile,
            'paths' => array_slice($paths, 0, 80),
            'excerpts' => $excerpts,
        ];
    }

    /** @return list<string> */
    public static function rank(array $tree, string $focus): array
    {
        $words = array_values(array_unique(preg_split('/[^a-z0-9]+/', Str::lower($focus), -1, PREG_SPLIT_NO_EMPTY)));
        $words = array_filter($words, static fn (string $word): bool => strlen($word) >= 4);
        $scores = [];
        foreach ($tree as $file) {
            $path = $file['path'];
            if (($file['size'] ?? PHP_INT_MAX) > 128_000 || ! self::supports($path)) {
                continue;
            }
            if (self::isLockfile($path)) {
                continue;
            }
            $name = Str::lower(pathinfo($path, PATHINFO_FILENAME));
            $score = match (true) {
                in_array($path, ['package.json', 'composer.json', 'pyproject.toml', 'requirements.txt', 'index.html', 'public/index.html', 'bootstrap/app.php'], true) => 5,
                preg_match('~^(?:next|nuxt|vite|svelte|astro|tailwind)\.config\.|^(?:app|src)/(?:layout|page|App|main|index)\.|^(?:server|index|app|main|manage)\.(?:[cm]?[jt]s|py|go)$~', $path) === 1 => 4,
                str_starts_with($path, 'routes/') || str_starts_with($path, 'pages/') || str_starts_with($path, 'src/pages/') || str_starts_with($path, 'app/api/') || str_starts_with($path, 'src/app/') => 3,
                str_starts_with($path, 'app/Http/') || str_starts_with($path, 'src/components/') || str_starts_with($path, 'components/') || str_starts_with($path, 'server/') => 2,
                str_starts_with($path, 'resources/views/') || str_starts_with($path, 'config/') || str_starts_with($path, 'templates/') || str_starts_with($path, 'styles/') || str_starts_with($path, 'css/') || str_starts_with($path, 'js/') => 1,
                default => 0,
            };
            foreach ($words as $word) {
                $score += str_contains($name, $word) || str_contains(Str::lower($path), $word) ? 4 : 0;
            }
            $scores[$path] = $score;
        }
        arsort($scores);

        return array_keys($scores);
    }

    public static function supports(string $path): bool
    {
        if ($path === '' || strlen($path) > 512 || str_starts_with($path, '/')
            || str_contains($path, '..') || str_contains($path, '//')
            || str_starts_with($path, 'public/build/') || str_starts_with($path, 'bootstrap/cache/')
            || $path === 'public/index.php' || $path === 'public/hot'
            || preg_match('~^[A-Za-z0-9_.@/-]+$~D', $path) !== 1) {
            return false;
        }

        $baseLower = strtolower(basename($path));
        if (str_starts_with($baseLower, 'dockerfile')
            || preg_match('/^(?:docker-)?compose(?:\.[a-z0-9_-]+)?\.ya?ml$/iD', $baseLower) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            $lower = strtolower($segment);
            if (in_array($lower, self::BLOCKED_SEGMENTS, true)
                || preg_match('/^(?:\.env(?:\..*)?|auth\.json|credentials(?:\..*)?|secrets?(?:\..*)?|.*\.sqlite|.*\.db)$/iD', $segment) === 1
                || preg_match('/\.(?:pem|key|p12|pfx|crt|cer|der)$/iD', $segment) === 1) {
                return false;
            }
        }

        if (in_array($path, self::ROOT_MANIFESTS, true)) {
            return true;
        }

        // Prevent tests/ from masquerading as application files when checked separately by PatchPolicy.
        if (self::isTestPath($path)) {
            return false;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($baseLower === '.htaccess') {
            return true;
        }

        return in_array($ext, self::ALLOWED_SOURCE_EXTENSIONS, true);
    }

    public static function supportsFrameworkFile(string $path): bool
    {
        if (! self::supports($path)) {
            return false;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($ext, ['html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'jsx', 'ts', 'tsx', 'mjs', 'cjs', 'vue', 'svelte', 'astro', 'svg', 'json'], true);
    }

    public static function isTestPath(string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '//') || str_starts_with($path, '/')) {
            return false;
        }

        return preg_match('~^tests/(?:Feature|Unit)/[A-Za-z0-9_/]+Test\.php$~D', $path) === 1
            || preg_match('~^(?:(?:tests?|__tests__|spec|e2e|src)/)?[A-Za-z0-9_./-]+\.(?:test|spec)\.(?:[cm]?[jt]sx?)$~D', $path) === 1
            || preg_match('~^tests?/(?:test_[A-Za-z0-9_/]+|[A-Za-z0-9_/]+_test)\.py$~D', $path) === 1
            || preg_match('~^[A-Za-z0-9_./-]+_test\.go$~D', $path) === 1
            || preg_match('~^spec/[A-Za-z0-9_./-]+_spec\.rb$~D', $path) === 1;
    }

    public static function isLockfile(string $path): bool
    {
        return in_array(basename($path), self::LOCKFILE_NAMES, true);
    }
}
