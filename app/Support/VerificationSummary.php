<?php

namespace App\Support;

class VerificationSummary
{
    /**
     * Build a stack-agnostic, operator-readable verification summary from sandbox checks.
     *
     * @param  array<string, mixed>  $verification
     * @param  array<string, mixed>|null  $patchFiles
     * @return array{
     *     final: list<array{command: string, detail: ?string, ok: bool, count: int, duration: ?string}>,
     *     earlier: list<array{command: string, detail: ?string, ok: bool, duration: ?string}>
     * }
     */
    public static function fromVerification(array $verification, ?array $patchFiles = null): array
    {
        $rawChecks = is_array($verification['sandbox_checks'] ?? null)
            ? array_values(array_filter($verification['sandbox_checks'], 'is_array'))
            : [];

        if ($rawChecks === []) {
            return ['final' => [], 'earlier' => []];
        }

        $finalDigest = is_array($patchFiles) && $patchFiles !== []
            ? hash('sha256', json_encode($patchFiles, JSON_THROW_ON_ERROR))
            : null;

        $finalRaw = [];
        $earlierRaw = [];

        if ($finalDigest !== null) {
            foreach ($rawChecks as $check) {
                if (($check['digest'] ?? null) === $finalDigest) {
                    $finalRaw[] = $check;
                } else {
                    $earlierRaw[] = $check;
                }
            }
        }

        if ($finalRaw === []) {
            $lastIndexByCommand = [];
            foreach ($rawChecks as $index => $check) {
                $cmd = trim((string) ($check['command'] ?? ''));
                $lastIndexByCommand[$cmd] = $index;
            }
            $finalIndices = array_flip(array_values($lastIndexByCommand));
            $earlierRaw = [];
            foreach ($rawChecks as $index => $check) {
                if (isset($finalIndices[$index])) {
                    $finalRaw[] = $check;
                } else {
                    $earlierRaw[] = $check;
                }
            }
        }

        return [
            'final' => self::groupFinalChecks($finalRaw),
            'earlier' => array_map(static fn (array $check): array => self::formatSingle($check), $earlierRaw),
        ];
    }

    /**
     * Group repeated single-file checks that share the exact same command prefix (e.g. `<tool> <flag> <file>`).
     *
     * @param  list<array<string, mixed>>  $checks
     * @return list<array{command: string, detail: ?string, ok: bool, count: int, duration: ?string}>
     */
    private static function groupFinalChecks(array $checks): array
    {
        $grouped = [];

        foreach ($checks as $check) {
            $command = trim((string) ($check['command'] ?? 'sandbox'));
            $ok = ($check['ok'] ?? false) === true;
            $detail = self::cleanSummary($check['summary'] ?? null);
            $durationMs = is_int($check['duration_ms'] ?? null) ? $check['duration_ms'] : null;
            $prefix = self::singleFileCommandPrefix($command);

            if ($prefix !== null && isset($grouped['prefix:'.$prefix])) {
                $key = 'prefix:'.$prefix;
                $grouped[$key]['count']++;
                $grouped[$key]['command'] = $prefix;
                $grouped[$key]['ok'] = $grouped[$key]['ok'] && $ok;
                if ($durationMs !== null) {
                    $grouped[$key]['duration_ms'] = ($grouped[$key]['duration_ms'] ?? 0) + $durationMs;
                }
                if (! $ok && $detail !== null) {
                    $grouped[$key]['detail'] = $detail;
                }

                continue;
            }

            $key = $prefix !== null ? 'prefix:'.$prefix : 'item:'.count($grouped);
            $grouped[$key] = [
                'command' => $command,
                'detail' => $detail,
                'ok' => $ok,
                'count' => 1,
                'duration_ms' => $durationMs,
            ];
        }

        $result = [];
        foreach ($grouped as $item) {
            $detail = $item['detail'];
            if ($item['count'] > 1 && $item['ok']) {
                $detail = trans_choice('run-results.sandbox.files_checked', $item['count'], ['count' => $item['count']]);
            }

            $result[] = [
                'command' => $item['command'],
                'detail' => $detail,
                'ok' => $item['ok'],
                'count' => $item['count'],
                'duration' => self::formatDuration($item['duration_ms']),
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $check
     * @return array{command: string, detail: ?string, ok: bool, duration: ?string}
     */
    private static function formatSingle(array $check): array
    {
        return [
            'command' => trim((string) ($check['command'] ?? 'sandbox')),
            'detail' => self::cleanSummary($check['summary'] ?? null),
            'ok' => ($check['ok'] ?? false) === true,
            'duration' => self::formatDuration(is_int($check['duration_ms'] ?? null) ? $check['duration_ms'] : null),
        ];
    }

    /**
     * Detect `<tool> <flag> <single-file-path>` invocations generically across any language/toolchain.
     */
    private static function singleFileCommandPrefix(string $command): ?string
    {
        if (preg_match('/^([^\s]+\s+-[^\s]+)\s+([^\s]+\.[a-z0-9]{1,8})$/i', $command, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Strip raw terminal formatting noise (ANSI codes, ASCII table borders, dot-leader progress bars).
     */
    private static function cleanSummary(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $text = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', trim($raw)) ?? trim($raw);
        $segments = preg_split('/\s*\|\s*|\r?\n/', $text) ?: [];

        $clean = [];
        foreach ($segments as $segment) {
            $part = trim($segment);
            if ($part === '') {
                continue;
            }
            // Drop ASCII table borders (+---+---+, ---+---) and purely decorative punctuation.
            if (preg_match('/^[\s+\-=|:*_.]+$/', $part) === 1) {
                continue;
            }
            // Drop terminal dot-leader progress bars (e.g. "package ......... DONE").
            if (preg_match('/\.{5,}\s*\S+$/', $part) === 1) {
                continue;
            }
            // Drop raw table column headers like "Reported at" followed by an ISO timestamp.
            if (preg_match('/^(?:Reported at|\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})/', $part) === 1) {
                continue;
            }

            $part = preg_replace('/\s{2,}/', ' ', $part) ?? $part;
            if (! in_array($part, $clean, true)) {
                $clean[] = $part;
            }
        }

        if ($clean === []) {
            return null;
        }

        $joined = implode(' · ', array_slice($clean, 0, 2));
        if (mb_strlen($joined) > 160) {
            $joined = rtrim(mb_substr($joined, 0, 157)).'…';
        }

        return $joined;
    }

    private static function formatDuration(?int $ms): ?string
    {
        if ($ms === null || $ms <= 0) {
            return null;
        }

        if ($ms < 1000) {
            return number_format($ms / 1000, 1).'s';
        }

        $seconds = (int) round($ms / 1000);
        if ($seconds < 60) {
            return $seconds.'s';
        }

        return sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60);
    }
}
