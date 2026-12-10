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
        'phpunit.xml',
        'phpunit.xml.dist',
        'vite.config.js',
        'vite.config.ts',
        'vite.config.mjs',
        'tsconfig.json',
        'tailwind.config.js',
        'tailwind.config.ts',
        'postcss.config.js',
        'postcss.config.cjs',
        'eslint.config.js',
        'eslint.config.mjs',
        'next.config.js',
        'next.config.mjs',
        'next.config.ts',
        'nuxt.config.ts',
        'svelte.config.js',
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
        foreach ($files as $path => $content) {
            if (in_array(basename($path), ['composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml'], true)) {
                continue;
            }
            $slice = mb_substr($content, 0, 12_000);
            if ($totalChars + mb_strlen($slice) > 140_000) {
                break;
            }
            $excerpts[$path] = $slice;
            $totalChars += mb_strlen($slice);
        }

        return [
            'status' => $excerpts === [] ? 'empty' : 'read',
            'revision' => $sha,
            'revision_source' => $reference['origin'] ?? null,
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
            if (in_array(basename($path), ['composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml'], true)) {
                continue;
            }
            $name = Str::lower(pathinfo($path, PATHINFO_FILENAME));
            $score = match (true) {
                in_array($path, ['composer.json', 'package.json', 'bootstrap/app.php'], true) => 4,
                str_starts_with($path, 'routes/') => 3,
                str_starts_with($path, 'app/Http/') => 2,
                str_starts_with($path, 'resources/views/') || str_starts_with($path, 'config/') => 1,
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
            || $path === 'public/index.php' || $path === 'public/hot') {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            $lower = strtolower($segment);
            if (in_array($lower, ['.', '..', '.git', '.aws', '.ssh', 'vendor', 'node_modules', 'storage', 'secrets', 'credentials', 'private_keys', 'private-keys'], true)
                || preg_match('/^(?:\.env(?:\..*)?|auth\.json|credentials(?:\..*)?|secrets?(?:\..*)?)$/iD', $segment) === 1
                || preg_match('/\.(?:pem|key|p12|pfx)$/iD', $segment) === 1) {
                return false;
            }
        }

        if (str_starts_with(strtolower($path), '.github/workflows/')) {
            return false;
        }

        if (in_array($path, self::ROOT_MANIFESTS, true)) {
            return true;
        }

        return preg_match('~^(?:(?:app|bootstrap|config|database/(?:migrations|seeders|factories)|resources/(?:views|lang)|routes|lang)/[A-Za-z0-9_./-]+\.(?:php|json)|(?:public|resources/(?:js|css|scss))/[A-Za-z0-9_./-]+\.(?:[cm]?[jt]sx?|css|scss|sass|less|vue|svelte|svg|json|webmanifest|txt))$~D', $path) === 1
            || self::supportsFrameworkFile($path);
    }

    public static function supportsFrameworkFile(string $path): bool
    {
        return preg_match('~^(?:src/)?(?:app|pages|server|routes|backend|components|client|frontend|lib|styles|utils|hooks|middleware|api|services)/[A-Za-z0-9_./-]+\.(?:[cm]?[jt]sx?|css|scss|vue|svelte|json|html)$~D', $path) === 1;
    }

    public static function isLockfile(string $path): bool
    {
        return in_array(basename($path), ['composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml'], true);
    }
}
