<?php

namespace App\Services;

use InvalidArgumentException;

class PatchPolicy
{
    public const MAX_FILES = 40;

    public const MAX_FILE_BYTES = 524_288;

    public const MAX_LOCKFILE_BYTES = 1_572_864;

    public const MAX_TOTAL_BYTES = 3_145_728;

    public function validate(array $files, array $originalFiles = []): string
    {
        return (string) $this->validateFiles($files, $originalFiles, browserProposal: false, candidate: false);
    }

    public function validateBrowserProposal(array $files, array $originalFiles): void
    {
        $this->validateFiles($files, $originalFiles, browserProposal: true, candidate: false);
    }

    public function validateProposal(array $files, array $originalFiles): void
    {
        $this->validateFiles($files, $originalFiles, browserProposal: false, candidate: true);
    }

    private function validateFiles(array $files, array $originalFiles, bool $browserProposal, bool $candidate = false): ?string
    {
        if (! $files || count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('A repair must change between one and '.self::MAX_FILES.' files.');
        }

        $bytes = 0;
        $test = null;
        $hasApplicationChange = false;

        foreach ($files as $path => $content) {
            if (! is_string($path) || ! is_string($content)
                || str_contains($path, '..') || str_contains($path, '//') || str_starts_with($path, '/')
                || str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
                throw new InvalidArgumentException('The proposed patch contains a file outside the permitted repair scope.');
            }

            $isTestPath = GuidedProjectSource::isTestPath($path) || str_starts_with($path, 'tests/');
            if ($isTestPath) {
                $isPhpunitTest = preg_match('~^tests/(?:Feature|Unit)/[A-Za-z0-9_/]+Test\.php$~D', $path) === 1;
                if (! $candidate && ! $isPhpunitTest) {
                    throw new InvalidArgumentException('Automated test additions must match tests/Feature/*Test.php or tests/Unit/*Test.php.');
                }
                if ($candidate && ! GuidedProjectSource::isTestPath($path)) {
                    throw new InvalidArgumentException('Automated test additions must match an approved test path pattern (PHPUnit, Vitest/Jest, pytest, Go, or RSpec).');
                }
                if (isset($originalFiles[$path])) {
                    throw new InvalidArgumentException('Existing tests cannot be replaced by an automated repair. Add a new regression test.');
                }
                if (! $candidate && $test !== null) {
                    throw new InvalidArgumentException('Verified sandbox repairs require a single new regression test file.');
                }
                if (! $candidate && ! str_starts_with($path, 'tests/Feature/')) {
                    throw new InvalidArgumentException('Verified sandbox repairs require a tests/Feature/*Test.php regression file.');
                }
                $test ??= $path;
            } else {
                $allowed = GuidedProjectSource::supports($path);
                if (! $allowed || ($browserProposal && ! str_starts_with($path, 'public/') && ! GuidedProjectSource::supportsFrameworkFile($path) && ! str_starts_with($path, 'resources/'))) {
                    throw new InvalidArgumentException('The proposed patch contains a file outside the permitted repair scope.');
                }
                $hasApplicationChange = true;
            }

            $fileLimit = GuidedProjectSource::isLockfile($path) ? self::MAX_LOCKFILE_BYTES : self::MAX_FILE_BYTES;
            $size = strlen($content);
            if ($size > $fileLimit) {
                throw new InvalidArgumentException("File '{$path}' exceeds the maximum permitted repair file size.");
            }
            $bytes += $size;
        }

        if ($bytes > self::MAX_TOTAL_BYTES || (! $browserProposal && ! $candidate && $test === null) || ! $hasApplicationChange) {
            throw new InvalidArgumentException('A repair must modify at least one application or dependency file and stay within the 3 MB total budget.');
        }

        return $test;
    }
}
