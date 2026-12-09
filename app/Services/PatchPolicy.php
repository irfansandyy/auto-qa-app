<?php

namespace App\Services;

use InvalidArgumentException;

class PatchPolicy
{
    public function validate(array $files, array $originalFiles = []): string
    {
        return $this->validateFiles($files, $originalFiles, browserProposal: false);
    }

    public function validateBrowserProposal(array $files, array $originalFiles): void
    {
        $this->validateFiles($files, $originalFiles, browserProposal: true);
    }

    public function validateProposal(array $files, array $originalFiles): void
    {
        $this->validateFiles($files, $originalFiles, browserProposal: false, candidate: true);
    }

    private function validateFiles(array $files, array $originalFiles, bool $browserProposal, bool $candidate = false): ?string
    {
        if (! $files || count($files) > 5) {
            throw new InvalidArgumentException('A repair must change between one and five files.');
        }
        $bytes = 0;
        $test = null;
        $hasApplicationChange = false;
        foreach ($files as $path => $content) {
            $frameworkProposal = is_string($path) && (
                ($candidate && GuidedProjectSource::supports($path))
                || ($browserProposal && GuidedProjectSource::supportsFrameworkFile($path))
            );
            if (! is_string($path) || ! is_string($content)
                || (! $frameworkProposal && ! preg_match('~^(?:(?:app|resources/views|routes|tests/Feature)/[A-Za-z0-9_./-]+\.php|public/[A-Za-z0-9_./-]+\.(?:js|css))$~D', $path))
                || str_starts_with($path, 'public/build/') || str_contains($path, '..') || str_contains($path, '//') || str_contains($path, "\0")
                || ($browserProposal && ! $frameworkProposal && ! str_starts_with($path, 'public/'))) {
                throw new InvalidArgumentException('The proposed patch contains a file outside the permitted repair scope.');
            }
            $bytes += strlen($content);
            if (str_starts_with($path, 'tests/')) {
                if (isset($originalFiles[$path]) || $test || ! str_ends_with($path, 'Test.php')) {
                    throw new InvalidArgumentException('Existing tests cannot be replaced by an automated repair. Add a new regression test.');
                }
                $test = $path;
            } elseif (! array_key_exists($path, $originalFiles)) {
                throw new InvalidArgumentException('Automated repairs may only change existing application files.');
            } else {
                $hasApplicationChange = true;
            }
        }
        if ($bytes > 65536 || (! $browserProposal && ! $candidate && ! $test) || ! $hasApplicationChange) {
            throw new InvalidArgumentException('A repair needs a new regression test and must stay below 64 KB.');
        }

        return $test;
    }
}
