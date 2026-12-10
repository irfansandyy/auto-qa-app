<?php

namespace App\Services;

use App\Models\QaRun;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RunActivityFeed
{
    private const THROTTLE_MS = 200.0;

    private const MAX_TEXT_CHARS = 200_000;

    private int|string|null $runId = null;

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    /** @var array<string, float> */
    private array $lastFlushAt = [];

    /** @var array<string, int> */
    private array $startedHr = [];

    private int $sequence = 0;

    public function reset(): void
    {
        $this->runId = $this->activeRunId();
        $this->entries = [];
        $this->lastFlushAt = [];
        $this->startedHr = [];
        $this->sequence = 0;
    }

    public function startThinking(string $phase, string $title, ?string $model = null): ?string
    {
        if ($this->activeRunId() === null) {
            return null;
        }
        $this->syncRunScope();
        $id = $this->nextId();
        $this->startedHr[$id] = hrtime(true);
        $this->lastFlushAt[$id] = $this->nowMs();
        $this->entries[] = [
            'id' => $id,
            'kind' => 'thinking',
            'phase' => $phase,
            'status' => 'running',
            'title' => $this->scrubLine($title, 140),
            'model' => is_string($model) && trim($model) !== '' ? $this->scrubLine($model, 80) : null,
            'target' => null,
            'detail' => null,
            'thought' => null,
            'response' => null,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'duration_ms' => null,
        ];
        $this->flush();

        return $id;
    }

    public function updateThinking(?string $entryId, string $thoughtText): void
    {
        if ($entryId === null || $this->activeRunId() === null) {
            return;
        }
        $this->syncRunScope();
        $index = $this->findIndex($entryId);
        if ($index === null || ($this->entries[$index]['status'] ?? null) !== 'running') {
            return;
        }
        $hadThought = is_string($this->entries[$index]['thought'] ?? null) && $this->entries[$index]['thought'] !== '';
        $cleaned = $this->scrubThought($thoughtText);
        if ($cleaned === '' || $cleaned === ($this->entries[$index]['thought'] ?? null)) {
            return;
        }
        $this->entries[$index]['thought'] = $cleaned;
        $nowMs = $this->nowMs();
        if (! $hadThought || ($nowMs - ($this->lastFlushAt[$entryId] ?? 0.0)) >= self::THROTTLE_MS) {
            $this->lastFlushAt[$entryId] = $nowMs;
            $this->flush();
        }
    }

    public function updateResponse(?string $entryId, string $responseText): void
    {
        if ($entryId === null || $this->activeRunId() === null) {
            return;
        }
        $this->syncRunScope();
        $index = $this->findIndex($entryId);
        if ($index === null || ($this->entries[$index]['status'] ?? null) !== 'running') {
            return;
        }
        $hadResponse = is_string($this->entries[$index]['response'] ?? null) && $this->entries[$index]['response'] !== '';
        $cleaned = $this->scrubThought($responseText);
        if ($cleaned === '' || $cleaned === ($this->entries[$index]['response'] ?? null)) {
            return;
        }
        $this->entries[$index]['response'] = $cleaned;
        $nowMs = $this->nowMs();
        if (! $hadResponse || ($nowMs - ($this->lastFlushAt[$entryId] ?? 0.0)) >= self::THROTTLE_MS) {
            $this->lastFlushAt[$entryId] = $nowMs;
            $this->flush();
        }
    }

    public function finishThinking(?string $entryId, ?string $finalThought = null, string $status = 'done', ?string $detail = null, ?string $finalResponse = null): void
    {
        if ($entryId === null || $this->activeRunId() === null) {
            return;
        }
        $this->syncRunScope();
        $index = $this->findIndex($entryId);
        if ($index === null) {
            return;
        }
        if (is_string($finalThought) && trim($finalThought) !== '') {
            $cleaned = $this->scrubThought($finalThought);
            if ($cleaned !== '') {
                $this->entries[$index]['thought'] = $cleaned;
            }
        }
        if (is_string($finalResponse) && trim($finalResponse) !== '') {
            $cleanedResponse = $this->scrubThought($finalResponse);
            if ($cleanedResponse !== '') {
                $this->entries[$index]['response'] = $cleanedResponse;
            }
        }
        $this->entries[$index]['status'] = in_array($status, ['done', 'error'], true) ? $status : 'done';
        if ($detail !== null && trim($detail) !== '') {
            $this->entries[$index]['detail'] = $this->scrubLine($detail, 120);
        }
        $this->entries[$index]['finished_at'] = now()->toIso8601String();
        $this->entries[$index]['duration_ms'] = $this->elapsedMs($entryId);
        $this->flush();
    }

    public function startTool(string $phase, string $title, ?string $target = null, ?string $detail = null): ?string
    {
        if ($this->activeRunId() === null) {
            return null;
        }
        $this->syncRunScope();
        $id = $this->nextId();
        $this->startedHr[$id] = hrtime(true);
        $this->entries[] = [
            'id' => $id,
            'kind' => 'tool',
            'phase' => $phase,
            'status' => 'running',
            'title' => $this->scrubLine($title, 140),
            'model' => null,
            'target' => $target !== null && trim($target) !== '' ? $this->scrubLine($target, 160) : null,
            'detail' => $detail !== null && trim($detail) !== '' ? $this->scrubLine($detail, 120) : null,
            'thought' => null,
            'response' => null,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'duration_ms' => null,
        ];
        $this->flush();

        return $id;
    }

    public function finishTool(?string $entryId, string $status = 'done', ?string $detail = null, ?string $title = null): void
    {
        if ($entryId === null || $this->activeRunId() === null) {
            return;
        }
        $this->syncRunScope();
        $index = $this->findIndex($entryId);
        if ($index === null) {
            return;
        }
        $this->entries[$index]['status'] = in_array($status, ['done', 'error'], true) ? $status : 'done';
        if ($title !== null && trim($title) !== '') {
            $this->entries[$index]['title'] = $this->scrubLine($title, 140);
        }
        if ($detail !== null && trim($detail) !== '') {
            $this->entries[$index]['detail'] = $this->scrubLine($detail, 120);
        }
        $this->entries[$index]['finished_at'] = now()->toIso8601String();
        $this->entries[$index]['duration_ms'] = $this->elapsedMs($entryId);
        $this->flush();
    }

    public function recordStage(string $phase, string $title, ?string $target = null, ?string $detail = null): void
    {
        if ($this->activeRunId() === null) {
            return;
        }
        $this->syncRunScope();
        $now = now()->toIso8601String();
        $id = $this->nextId();
        $this->entries[] = [
            'id' => $id,
            'kind' => 'stage',
            'phase' => $phase,
            'status' => 'done',
            'title' => $this->scrubLine($title, 140),
            'model' => null,
            'target' => $target !== null && trim($target) !== '' ? $this->scrubLine($target, 160) : null,
            'detail' => $detail !== null && trim($detail) !== '' ? $this->scrubLine($detail, 120) : null,
            'thought' => null,
            'response' => null,
            'started_at' => $now,
            'finished_at' => $now,
            'duration_ms' => null,
        ];
        $this->flush();
    }

    /**
     * Finalize any still-running feed entries without slicing history.
     *
     * @param  array<int|string, mixed>  $entries
     * @return list<array<string, mixed>>
     */
    public static function finalizeEntries(array $entries, string $runningStatus = 'done', ?string $runningDetail = null): array
    {
        $status = in_array($runningStatus, ['done', 'error'], true) ? $runningStatus : 'done';
        $now = now();
        $finishedAt = $now->toIso8601String();
        $detail = null;
        if (is_string($runningDetail) && trim($runningDetail) !== '') {
            $cleanedDetail = preg_replace('/[\x00-\x1f\x7f]/u', ' ', $runningDetail) ?? '';
            $collapsedDetail = preg_replace('/\s+/u', ' ', trim($cleanedDetail)) ?? '';
            if ($collapsedDetail !== '') {
                $detail = mb_substr($collapsedDetail, 0, 120);
            }
        }

        $finalized = [];
        foreach (array_values(array_filter($entries, 'is_array')) as $entry) {
            if (($entry['status'] ?? null) !== 'running') {
                $finalized[] = $entry;

                continue;
            }
            $updated = [
                ...$entry,
                'status' => $status,
                'finished_at' => $entry['finished_at'] ?? $finishedAt,
            ];
            if ($detail !== null) {
                $updated['detail'] = $detail;
            }
            if (! isset($updated['duration_ms']) && is_string($updated['started_at'] ?? null)) {
                try {
                    $updated['duration_ms'] = max(0, (int) round(Carbon::parse($updated['started_at'])->diffInMilliseconds($now)));
                } catch (\Throwable) {
                }
            }
            $finalized[] = $updated;
        }

        return $finalized;
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        if ($this->activeRunId() !== $this->runId) {
            return [];
        }

        return $this->entries;
    }

    private function activeRunId(): int|string|null
    {
        $runId = Context::getHidden('qa_run_id');

        return is_int($runId) || is_string($runId) ? $runId : null;
    }

    private function syncRunScope(): void
    {
        $active = $this->activeRunId();
        if ($active !== $this->runId) {
            $this->reset();
        }
    }

    private function nextId(): string
    {
        $this->sequence++;

        return 'act-'.$this->sequence;
    }

    private function nowMs(): float
    {
        return hrtime(true) / 1_000_000.0;
    }

    private function findIndex(string $entryId): ?int
    {
        foreach ($this->entries as $index => $entry) {
            if (($entry['id'] ?? null) === $entryId) {
                return $index;
            }
        }

        return null;
    }

    private function elapsedMs(string $entryId): ?int
    {
        if (! isset($this->startedHr[$entryId])) {
            return null;
        }
        $elapsed = (int) round((hrtime(true) - $this->startedHr[$entryId]) / 1_000_000);
        unset($this->startedHr[$entryId]);

        return max(0, $elapsed);
    }

    private function flush(): void
    {
        $runId = $this->activeRunId();
        if ($runId === null) {
            return;
        }
        $feed = $this->entries;
        $activeTitle = null;
        for ($i = count($feed) - 1; $i >= 0; $i--) {
            if (($feed[$i]['status'] ?? null) === 'running' && is_string($feed[$i]['title'] ?? null)) {
                $target = is_string($feed[$i]['target'] ?? null) && $feed[$i]['target'] !== ''
                    ? ' · '.Str::limit($feed[$i]['target'], 60)
                    : '';
                $activeTitle = $feed[$i]['title'].$target;
                break;
            }
        }

        try {
            DB::transaction(function () use ($runId, $feed, $activeTitle): void {
                $run = QaRun::query()->whereKey($runId)->lockForUpdate()->first();
                if ($run === null || $run->isFinished()) {
                    return;
                }
                $report = is_array($run->report) ? $run->report : [];
                $progress = is_array($report['progress'] ?? null) ? $report['progress'] : [];
                if ($activeTitle !== null) {
                    $progress['activity'] = $activeTitle;
                }
                $progress['feed'] = $feed;
                $progress['updated_at'] = now()->toIso8601String();
                $run->forceFill(['report' => [...$report, 'progress' => $progress]])->save();
            });
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'no such table')) {
                throw $exception;
            }
        }
    }

    private function scrubLine(string $text, int $maxLength): string
    {
        $cleaned = preg_replace('/[\x00-\x1f\x7f]/u', ' ', $this->redactSecrets($text)) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', trim($cleaned)) ?? '';

        return mb_substr($collapsed, 0, $maxLength);
    }

    private function scrubThought(string $text): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $this->redactSecrets($text)) ?? '';
        $cleaned = str_replace(["\r\n", "\r"], "\n", $cleaned);
        $cleaned = preg_replace("/\n{3,}/", "\n\n", trim($cleaned)) ?? '';
        if (mb_strlen($cleaned) > self::MAX_TEXT_CHARS) {
            return mb_substr($cleaned, 0, self::MAX_TEXT_CHARS - 1).'…';
        }

        return $cleaned;
    }

    private function redactSecrets(string $text): string
    {
        $secrets = [];
        $hidden = Context::getHidden('qa_redacted_secrets', []);
        if (is_array($hidden)) {
            foreach ($hidden as $secret) {
                if (is_string($secret) && strlen($secret) >= 4) {
                    $secrets[] = $secret;
                    $encoded = urlencode($secret);
                    if ($encoded !== $secret) {
                        $secrets[] = $encoded;
                    }
                }
            }
        }
        $pool = app(GeminiModelPool::class);
        foreach ($pool->keys() as $key) {
            if ($key !== '') {
                $secrets[] = $key;
            }
        }
        $proxyUrl = GeminiModelPool::proxyUrl();
        $proxyPassword = $proxyUrl ? parse_url($proxyUrl, PHP_URL_PASS) : null;
        if (is_string($proxyPassword) && $proxyPassword !== '') {
            $secrets[] = $proxyPassword;
        }
        foreach (['autoqa.senopati_api_key', 'autoqa.model_key', 'autoqa.browser_worker_token'] as $configKey) {
            $value = config($configKey);
            if (is_string($value) && strlen($value) >= 4) {
                $secrets[] = $value;
            }
        }
        foreach (array_unique($secrets) as $secret) {
            $text = str_ireplace($secret, '[redacted]', $text);
        }

        return preg_replace(
            [
                '/\bAIza[0-9A-Za-z_-]{20,}\b/',
                '/\bsk-[0-9A-Za-z_-]{16,}\b/',
                '/\bgh[pousr]_[0-9A-Za-z]{20,}\b/',
                '/\bBearer\s+[^\s]{16,}/i',
            ],
            '[redacted]',
            $text,
        ) ?? $text;
    }
}
