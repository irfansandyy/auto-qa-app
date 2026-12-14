<?php

namespace App\Livewire;

use App\Models\QaRun;
use App\Services\ModelClient;
use App\Services\ReportAnalytics;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

class ReportBrief extends Component
{
    #[Locked]
    public int $runId;

    public function generate(ModelClient $model, ReportAnalytics $analytics): void
    {
        $run = $this->ownedRun();
        $data = $analytics->forRun($run);
        $key = $analytics->cacheKey($run, $data);
        if (Cache::has($key)) {
            return;
        }
        try {
            $result = RateLimiter::attempt('qa-brief:'.auth()->id(), 4, function () use ($model, $data, $key) {
                $language = app()->getLocale() === 'id' ? 'Indonesian' : 'English';
                $answer = $model->forUser(auth()->user())->decide(
                    "In $language return JSON with summary and recommendation, each a short plain text string. Summarize QA metrics and prioritize one next action. Score is the guided pass percentage only. Null means unavailable. Runs may differ in scope. Never invent causes, fixes, tests or release readiness.",
                    $data, 25
                );
                foreach (['summary', 'recommendation'] as $field) {
                    if (! is_string($answer[$field] ?? null) || trim($answer[$field]) === '') {
                        throw new RuntimeException;
                    }
                    $brief[$field] = mb_substr(trim($answer[$field]), 0, 800);
                }
                Cache::put($key, $brief, now()->addDay());

                return true;
            });
            if (! $result) {
                $this->addError('brief', __('analytics.limit'));
            }
        } catch (RuntimeException) {
            $this->addError('brief', __('analytics.error'));
        }
    }

    private function ownedRun(): QaRun
    {
        $run = QaRun::whereHas('project', fn ($q) => $q->where('user_id', auth()->id()))->findOrFail($this->runId);
        abort_unless(auth()->check() && $run->isFinished(), 404);

        return $run;
    }

    public function render()
    {
        $run = $this->ownedRun();
        $analytics = app(ReportAnalytics::class);

        return view('livewire.report-brief', ['brief' => Cache::get($analytics->cacheKey($run, $analytics->forRun($run)))]);
    }
}
