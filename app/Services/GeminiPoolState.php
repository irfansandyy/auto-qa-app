<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class GeminiPoolState
{
    private const CACHE_PREFIX = 'autoqa:gemini_pool:v1:';

    public const RATE_WINDOW_SECONDS = 61.5;

    public const MAX_PACE_WAIT_MS = 70_000;

    private const INVALID_KEY_TTL_SECONDS = 3600;

    private const REGION_UNAVAILABLE_TTL_SECONDS = 1800;

    private const DAILY_RESET_BUFFER_SECONDS = 60;

    private const CURSOR_TTL_DAYS = 7;

    public function clock(): float
    {
        return now()->getPreciseTimestamp(3) / 1000.0;
    }

    public function keyFingerprint(#[\SensitiveParameter] string $apiKey): string
    {
        return substr(hash('sha256', $apiKey), 0, 16);
    }

    /** @param list<string> $keys */
    public function cursor(#[\SensitiveParameter] array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        $raw = (int) Cache::get($this->cursorCacheKey($keys), 0);

        return $raw >= 0 ? $raw % count($keys) : 0;
    }

    /** @param list<string> $keys */
    public function advanceCursor(#[\SensitiveParameter] array $keys, int $usedSlot): void
    {
        if ($keys === []) {
            return;
        }
        $next = ($usedSlot + 1) % count($keys);
        Cache::put($this->cursorCacheKey($keys), $next, now()->addDays(self::CURSOR_TTL_DAYS));
    }

    public function isRegionUnavailable(): bool
    {
        $until = Cache::get($this->regionUnavailableCacheKey());

        return is_numeric($until) && (float) $until > $this->clock();
    }

    public function markRegionUnavailable(int $ttlSeconds = self::REGION_UNAVAILABLE_TTL_SECONDS): void
    {
        $ttl = max(60, $ttlSeconds);
        Cache::put($this->regionUnavailableCacheKey(), $this->clock() + $ttl, $ttl + 5);
    }

    public function isKeyInvalid(string $keyFingerprint): bool
    {
        $until = Cache::get($this->invalidKeyCacheKey($keyFingerprint));

        return is_numeric($until) && (float) $until > $this->clock();
    }

    public function markKeyInvalid(string $keyFingerprint, int $ttlSeconds = self::INVALID_KEY_TTL_SECONDS): void
    {
        $ttl = max(60, $ttlSeconds);
        Cache::put($this->invalidKeyCacheKey($keyFingerprint), $this->clock() + $ttl, $ttl + 5);
    }

    public function isModelCooledDown(string $model): bool
    {
        $until = Cache::get($this->modelCooldownCacheKey($model));

        return is_numeric($until) && (float) $until > $this->clock();
    }

    public function markModelCooldown(string $model, int $seconds): void
    {
        $seconds = max(1, $seconds);
        $key = $this->modelCooldownCacheKey($model);
        $until = $this->clock() + $seconds;
        $existing = Cache::get($key);
        if (is_numeric($existing) && (float) $existing > $until) {
            return;
        }
        Cache::put($key, $until, $seconds + 5);
    }

    public function isSlotCooledDown(string $model, string $keyFingerprint): bool
    {
        $until = Cache::get($this->slotCooldownCacheKey($model, $keyFingerprint));

        return is_numeric($until) && (float) $until > $this->clock();
    }

    public function markSlotCooldown(string $model, string $keyFingerprint, int $seconds): void
    {
        $seconds = max(1, $seconds);
        $key = $this->slotCooldownCacheKey($model, $keyFingerprint);
        $until = $this->clock() + $seconds;
        $existing = Cache::get($key);
        if (is_numeric($existing) && (float) $existing > $until) {
            return;
        }
        Cache::put($key, $until, $seconds + 5);
    }

    public function nextDailyResetTimestamp(?int $retryAfterSeconds = null): int
    {
        $now = now();
        $resetAt = $now->copy()
            ->setTimezone('America/Los_Angeles')
            ->addDay()
            ->startOfDay()
            ->addSeconds(self::DAILY_RESET_BUFFER_SECONDS)
            ->timestamp;

        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $resetAt = max($resetAt, $now->timestamp + $retryAfterSeconds);
        }

        return $resetAt;
    }

    public function pacificDate(): string
    {
        return now()->copy()->setTimezone('America/Los_Angeles')->format('Y-m-d');
    }

    public function markSlotDailyExhausted(
        string $model,
        string $keyFingerprint,
        string $reason = 'daily_quota',
        ?int $retryAfterSeconds = null,
    ): int {
        $key = $this->slotDailyExhaustedCacheKey($model, $keyFingerprint);
        $resetAt = $this->nextDailyResetTimestamp($retryAfterSeconds);
        $existing = Cache::get($key);
        if (is_array($existing) && is_numeric($existing['until'] ?? null) && (int) $existing['until'] > $resetAt) {
            $resetAt = (int) $existing['until'];
        }
        $ttl = max(60, $resetAt - now()->timestamp + 60);
        Cache::put($key, ['until' => $resetAt, 'reason' => $reason], $ttl);

        return $resetAt;
    }

    /** @return array{until: int, reason: string}|null */
    public function slotDailyExhaustion(string $model, string $keyFingerprint): ?array
    {
        $entry = Cache::get($this->slotDailyExhaustedCacheKey($model, $keyFingerprint));
        if (! is_array($entry) || ! is_numeric($entry['until'] ?? null) || (float) $entry['until'] <= $this->clock()) {
            return null;
        }

        return [
            'until' => (int) $entry['until'],
            'reason' => is_string($entry['reason'] ?? null) ? $entry['reason'] : 'daily_quota',
        ];
    }

    public function isSlotDailyExhausted(string $model, string $keyFingerprint): bool
    {
        if ($this->slotDailyExhaustion($model, $keyFingerprint) !== null) {
            return true;
        }
        $limit = $this->rpdLimitFor($model);
        if ($limit !== null && $this->dailyRequestCount($model, $keyFingerprint) >= $limit) {
            $this->markSlotDailyExhausted($model, $keyFingerprint, 'daily_quota');

            return true;
        }

        return false;
    }

    public function dailyRequestCount(string $model, string $keyFingerprint): int
    {
        return max(0, (int) Cache::get($this->dailyCountCacheKey($model, $keyFingerprint), 0));
    }

    public function recordDailyRequest(string $model, string $keyFingerprint): int
    {
        $key = $this->dailyCountCacheKey($model, $keyFingerprint);
        $ttl = max(3600, $this->nextDailyResetTimestamp() - now()->timestamp + 3600);
        Cache::add($key, 0, $ttl);
        $count = Cache::increment($key);
        if ($count === false) {
            $count = $this->dailyRequestCount($model, $keyFingerprint) + 1;
            Cache::put($key, $count, $ttl);
        }
        $count = (int) $count;
        $limit = $this->rpdLimitFor($model);
        if ($limit !== null && $count >= $limit) {
            $this->markSlotDailyExhausted($model, $keyFingerprint, 'daily_quota');
        }

        return $count;
    }

    public function rpdLimitFor(string $model): ?int
    {
        $limits = config('autoqa.gemini_rpd_limits', []);
        $value = is_array($limits) ? ($limits[$model] ?? $limits['default'] ?? null) : null;
        if ($value === null) {
            $modelLimits = config('autoqa.gemini_model_limits', []);
            if (is_array($modelLimits)) {
                $value = $modelLimits[$model]['rpd'] ?? $modelLimits['default']['rpd'] ?? null;
            }
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return max(0, (int) $value);
        }

        return null;
    }

    public function rpmLimitFor(string $model): ?int
    {
        $limits = config('autoqa.gemini_rpm_limits', []);
        $value = is_array($limits) ? ($limits[$model] ?? $limits['default'] ?? null) : null;
        if ($value === null) {
            $modelLimits = config('autoqa.gemini_model_limits', []);
            if (is_array($modelLimits)) {
                $value = $modelLimits[$model]['rpm'] ?? $modelLimits['default']['rpm'] ?? null;
            }
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $rpm = (int) $value;

            return $rpm > 0 ? $rpm : null;
        }

        return null;
    }

    /** @return array{pace_ms: int, max_per_minute: ?int} */
    public function paceConfigFor(string $model): array
    {
        $rpm = $this->rpmLimitFor($model);
        if ($rpm !== null) {
            return [
                'pace_ms' => min(60_000, max(0, (int) ceil(60_000 / $rpm))),
                'max_per_minute' => $rpm,
            ];
        }
        $paceMs = min(60_000, max(0, (int) config('autoqa.gemini_tool_pace_ms', 12000)));
        if (str_starts_with($model, 'gemma-')) {
            $paceMs = min($paceMs, 2000);
        }
        $maxPerMinute = $paceMs >= 1000 ? max(1, (int) floor(60_000 / $paceMs)) : null;

        return [
            'pace_ms' => $paceMs,
            'max_per_minute' => $maxPerMinute,
        ];
    }

    /** @return list<array{start: float, end: float}> */
    public function slotTimingHistory(string $model, string $keyFingerprint): array
    {
        $raw = Cache::get($this->rpmWindowCacheKey($model, $keyFingerprint), []);
        if (! is_array($raw)) {
            return [];
        }
        $cutoff = $this->clock() - (self::RATE_WINDOW_SECONDS + 5.0);
        $history = [];
        foreach ($raw as $entry) {
            if (! is_array($entry) || ! is_numeric($entry['start'] ?? null) || ! is_numeric($entry['end'] ?? null)) {
                continue;
            }
            $end = (float) $entry['end'];
            if ($end >= $cutoff) {
                $history[] = ['start' => (float) $entry['start'], 'end' => $end];
            }
        }

        return $history;
    }

    public function recordSlotTiming(string $model, string $keyFingerprint, float $startedAt, float $endedAt): void
    {
        $cutoff = $endedAt - (self::RATE_WINDOW_SECONDS + 5.0);
        $history = array_values(array_filter(
            $this->slotTimingHistory($model, $keyFingerprint),
            static fn (array $entry): bool => $entry['end'] >= $cutoff,
        ));
        $history[] = ['start' => $startedAt, 'end' => max($startedAt, $endedAt)];
        if (count($history) > 60) {
            $history = array_slice($history, -60);
        }
        Cache::put($this->rpmWindowCacheKey($model, $keyFingerprint), $history, 120);
    }

    public function slotReadyAt(string $model, string $keyFingerprint): float
    {
        ['pace_ms' => $paceMs, 'max_per_minute' => $maxPerMinute] = $this->paceConfigFor($model);
        $history = $this->slotTimingHistory($model, $keyFingerprint);
        if ($paceMs <= 0 || $history === []) {
            return 0.0;
        }
        $last = $history[array_key_last($history)];
        $startSpacingMs = $paceMs + ($paceMs >= 10_000 ? 500 : 0);
        $readyAt = max(
            $last['start'] + $startSpacingMs / 1000.0,
            $last['end'] + min($paceMs, 2000) / 1000.0,
        );
        if ($maxPerMinute !== null && count($history) >= $maxPerMinute) {
            $oldestInWindow = $history[count($history) - $maxPerMinute];
            $readyAt = max($readyAt, $oldestInWindow['end'] + self::RATE_WINDOW_SECONDS);
        }

        return $readyAt;
    }

    public function plannedWaitMs(string $model, string $keyFingerprint, int $minDelayMs = 0): int
    {
        $now = $this->clock();
        $readyAt = $this->slotReadyAt($model, $keyFingerprint);
        $target = max($now + (max(0, $minDelayMs) / 1000.0), $readyAt);

        return max(0, (int) ceil(($target - $now) * 1000));
    }

    public function isSlotAvailable(string $model, string $keyFingerprint): bool
    {
        return ! $this->isRegionUnavailable()
            && ! $this->isModelCooledDown($model)
            && ! $this->isKeyInvalid($keyFingerprint)
            && ! $this->isSlotDailyExhausted($model, $keyFingerprint)
            && ! $this->isSlotCooledDown($model, $keyFingerprint);
    }

    /**
     * @param  list<string>  $models
     * @param  list<string>  $keys
     */
    public function hasAvailableSlot(array $models, #[\SensitiveParameter] array $keys, ?string $excludeModel = null, ?int $excludeSlot = null): bool
    {
        if ($this->isRegionUnavailable() || $models === [] || $keys === []) {
            return false;
        }
        foreach ($models as $model) {
            if ($this->isModelCooledDown($model)) {
                continue;
            }
            foreach ($keys as $slot => $key) {
                if ($excludeModel === $model && $excludeSlot === $slot) {
                    continue;
                }
                $fp = $this->keyFingerprint($key);
                if (! $this->isKeyInvalid($fp) && ! $this->isSlotDailyExhausted($model, $fp) && ! $this->isSlotCooledDown($model, $fp)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $keys
     */
    public function hasAvailableKeyOnModel(string $model, #[\SensitiveParameter] array $keys, ?int $excludeSlot = null): bool
    {
        if ($this->isRegionUnavailable() || $this->isModelCooledDown($model) || $keys === []) {
            return false;
        }
        foreach ($keys as $slot => $key) {
            if ($excludeSlot === $slot) {
                continue;
            }
            $fp = $this->keyFingerprint($key);
            if (! $this->isKeyInvalid($fp) && ! $this->isSlotDailyExhausted($model, $fp) && ! $this->isSlotCooledDown($model, $fp)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Order available keys for a model tier: immediately ready keys first in round-robin order,
     * followed by pacing-delayed keys sorted by shortest wait time (ties broken by round-robin order).
     *
     * @param  list<string>  $keys
     * @return list<array{slot: int, key: string, fingerprint: string, wait_ms: int}>
     */
    public function orderedCandidatesForModel(string $model, #[\SensitiveParameter] array $keys): array
    {
        if ($keys === [] || $this->isRegionUnavailable() || $this->isModelCooledDown($model)) {
            return [];
        }
        $count = count($keys);
        $cursor = $this->cursor($keys);
        $candidates = [];
        for ($offset = 0; $offset < $count; $offset++) {
            $slot = ($cursor + $offset) % $count;
            $key = $keys[$slot];
            $fp = $this->keyFingerprint($key);
            if ($this->isKeyInvalid($fp) || $this->isSlotDailyExhausted($model, $fp) || $this->isSlotCooledDown($model, $fp)) {
                continue;
            }
            $candidates[] = [
                'slot' => $slot,
                'key' => $key,
                'fingerprint' => $fp,
                'wait_ms' => $this->plannedWaitMs($model, $fp),
                'rr_order' => $offset,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            $aReady = $a['wait_ms'] === 0 ? 0 : 1;
            $bReady = $b['wait_ms'] === 0 ? 0 : 1;
            if ($aReady !== $bReady) {
                return $aReady <=> $bReady;
            }
            if ($a['wait_ms'] !== $b['wait_ms']) {
                return $a['wait_ms'] <=> $b['wait_ms'];
            }

            return $a['rr_order'] <=> $b['rr_order'];
        });

        return array_map(
            static fn (array $candidate): array => [
                'slot' => $candidate['slot'],
                'key' => $candidate['key'],
                'fingerprint' => $candidate['fingerprint'],
                'wait_ms' => $candidate['wait_ms'],
            ],
            $candidates,
        );
    }

    /** @param list<string> $keys */
    private function cursorCacheKey(#[\SensitiveParameter] array $keys): string
    {
        $fingerprints = array_map(fn (string $key): string => $this->keyFingerprint($key), $keys);
        $poolHash = substr(hash('sha256', implode('|', $fingerprints)), 0, 16);

        return self::CACHE_PREFIX.'cursor:'.$poolHash;
    }

    private function regionUnavailableCacheKey(): string
    {
        $endpointHash = substr(hash('sha256', GeminiModelPool::baseUrl().'|'.(GeminiModelPool::proxyUrl() ?? '')), 0, 16);

        return self::CACHE_PREFIX.'region_unavailable:'.$endpointHash;
    }

    private function invalidKeyCacheKey(string $keyFingerprint): string
    {
        return self::CACHE_PREFIX.'invalid_key:'.$keyFingerprint;
    }

    private function modelCooldownCacheKey(string $model): string
    {
        return self::CACHE_PREFIX.'model_cooldown:'.$model;
    }

    private function slotCooldownCacheKey(string $model, string $keyFingerprint): string
    {
        return self::CACHE_PREFIX.'slot_cooldown:'.$model.':'.$keyFingerprint;
    }

    private function slotDailyExhaustedCacheKey(string $model, string $keyFingerprint): string
    {
        return self::CACHE_PREFIX.'slot_daily:'.$model.':'.$keyFingerprint;
    }

    private function dailyCountCacheKey(string $model, string $keyFingerprint): string
    {
        return self::CACHE_PREFIX.'daily_count:'.$this->pacificDate().':'.$model.':'.$keyFingerprint;
    }

    private function rpmWindowCacheKey(string $model, string $keyFingerprint): string
    {
        return self::CACHE_PREFIX.'rpm_window:'.$model.':'.$keyFingerprint;
    }
}
