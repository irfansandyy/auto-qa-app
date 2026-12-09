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
            $files = $this->github->readFiles($project->repository_url, $sha, array_slice($paths, 0, 5));
        } catch (AuthorizationException|InvalidArgumentException|RuntimeException) {
            return ['status' => 'unavailable'];
        }

        $excerpts = [];
        foreach ($files as $path => $content) {
            $excerpts[$path] = mb_substr($content, 0, 1800);
        }

        return ['status' => $excerpts === [] ? 'empty' : 'read',
            'revision' => $sha, 'revision_source' => $reference['origin'] ?? null,
            'paths' => array_slice($paths, 0, 28), 'excerpts' => $excerpts];
    }

    /** @return list<string> */
    public static function rank(array $tree, string $focus): array
    {
        $words = array_values(array_unique(preg_split('/[^a-z0-9]+/', Str::lower($focus), -1, PREG_SPLIT_NO_EMPTY)));
        $words = array_filter($words, static fn (string $word): bool => strlen($word) >= 4);
        $scores = [];
        foreach ($tree as $file) {
            $path = $file['path'];
            if (($file['size'] ?? PHP_INT_MAX) > 24000 || ! self::supports($path)) {
                continue;
            }
            $name = Str::lower(pathinfo($path, PATHINFO_FILENAME));
            $score = str_starts_with($path, 'routes/') ? 2 : (str_starts_with($path, 'resources/views/') ? 1 : 0);
            foreach ($words as $word) {
                $score += str_contains($name, $word) ? 4 : 0;
            }
            $scores[$path] = $score;
        }
        arsort($scores);

        return array_keys($scores);
    }

    public static function supports(string $path): bool
    {
        return (preg_match('~^(?:(?:app|resources/views|routes)/[A-Za-z0-9_./-]+\.php|(?:public|resources/(?:js|css))/[A-Za-z0-9_./-]+\.(?:js|css))$~D', $path) === 1
            || self::supportsFrameworkFile($path))
            && ! str_starts_with($path, 'public/build/')
            && ! str_contains($path, '..') && ! str_contains($path, '//');
    }

    public static function supportsFrameworkFile(string $path): bool
    {
        return preg_match('~^(?:src/)?(?:app|pages|server|routes|backend|components|client|frontend|lib)/[A-Za-z0-9_./-]+\.(?:[cm]?[jt]s|[jt]sx)$~D', $path) === 1;
    }
}
