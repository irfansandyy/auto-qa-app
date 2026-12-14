<?php

namespace Tests\Feature;

use App\Livewire\ReportBrief;
use App\Models\QaRun;
use App\Services\ModelClient;
use App\Services\ReportAnalytics;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportBriefTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function finishedRun(): QaRun
    {
        $run = QaRun::factory()->create([
            'status' => 'completed',
            'report' => ['guided_scenarios' => [['status' => 'passed'], ['status' => 'failed']]],
        ]);
        $run->findings()->create([
            'title' => 'Private checkout detail', 'severity' => 'high', 'status' => 'observed',
            'expected' => 'Secret expected text', 'actual' => 'Secret actual text',
        ]);

        return $run;
    }

    private function expectModelAnswer(mixed $answer, ?\Closure $inspect = null): void
    {
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->andReturnSelf();
        $model->shouldReceive('decide')->andReturnUsing(function (string $prompt, array $data) use ($answer, $inspect) {
            if ($inspect !== null) {
                $inspect($prompt, $data);
            }

            return $answer;
        });
    }

    private function cachedBrief(QaRun $run): mixed
    {
        $analytics = app(ReportAnalytics::class);

        return Cache::get($analytics->cacheKey($run, $analytics->forRun($run)));
    }

    public function test_unfinished_run_has_no_brief(): void
    {
        $run = QaRun::factory()->create(['status' => 'running']);

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])->assertNotFound();
    }

    public function test_only_run_statistics_are_sent_to_the_model(): void
    {
        $run = $this->finishedRun();
        $sent = null;
        $this->expectModelAnswer(['summary' => 'Ringkas', 'recommendation' => 'Uji ulang'], function (string $prompt, array $data) use (&$sent): void {
            $sent = $prompt.json_encode($data);
        });

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])->call('generate');

        $this->assertNotNull($sent);
        $this->assertStringNotContainsString('Private checkout detail', $sent);
        $this->assertStringNotContainsString('Secret expected text', $sent);
        $this->assertStringNotContainsString('Secret actual text', $sent);
        $this->assertStringNotContainsString($run->diagnostic_id, $sent);
    }

    public function test_prompt_language_follows_the_interface_locale(): void
    {
        $run = $this->finishedRun();
        $prompts = [];
        $this->expectModelAnswer(['summary' => 'S', 'recommendation' => 'R'], function (string $prompt) use (&$prompts): void {
            $prompts[] = $prompt;
        });

        app()->setLocale('id');
        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])->call('generate');
        app()->setLocale('en');
        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])->call('generate');

        $this->assertStringStartsWith('In Indonesian ', $prompts[0]);
        $this->assertStringStartsWith('In English ', $prompts[1]);
    }

    public function test_brief_is_cached_separately_per_locale(): void
    {
        $run = $this->finishedRun();
        $analytics = app(ReportAnalytics::class);
        $data = $analytics->forRun($run);

        app()->setLocale('en');
        $english = $analytics->cacheKey($run, $data);
        app()->setLocale('id');
        $indonesian = $analytics->cacheKey($run, $data);

        $this->assertNotSame($english, $indonesian);
        $this->assertStringStartsWith('qa-brief:'.$run->id.':id:', $indonesian);
    }

    public function test_cache_key_changes_when_run_metrics_change(): void
    {
        $run = $this->finishedRun();
        $analytics = app(ReportAnalytics::class);
        $before = $analytics->cacheKey($run, $analytics->forRun($run));

        $run->findings()->create(['title' => 'New', 'severity' => 'low', 'status' => 'observed', 'expected' => 'x', 'actual' => 'y']);
        $after = $analytics->cacheKey($run->fresh(), $analytics->forRun($run->fresh()));

        $this->assertNotSame($before, $after);
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidAnswers(): array
    {
        return [
            'missing recommendation' => [['summary' => 'Only summary']],
            'empty summary' => [['summary' => '   ', 'recommendation' => 'Retry']],
            'non-string field' => [['summary' => ['nested'], 'recommendation' => 'Retry']],
            'no fields' => [[]],
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function test_invalid_model_answer_shows_error_and_is_not_cached(mixed $answer): void
    {
        $run = $this->finishedRun();
        $this->expectModelAnswer($answer);

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])
            ->call('generate')
            ->assertHasErrors('brief')
            ->assertSee(__('analytics.error'));

        $this->assertNull($this->cachedBrief($run));
    }

    public function test_long_answers_are_trimmed_to_800_characters(): void
    {
        $run = $this->finishedRun();
        $this->expectModelAnswer(['summary' => '  '.str_repeat('a', 1000), 'recommendation' => str_repeat('é', 900).'  ']);

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])->call('generate');

        $brief = $this->cachedBrief($run);
        $this->assertSame(800, mb_strlen($brief['summary']));
        $this->assertSame(str_repeat('a', 800), $brief['summary']);
        $this->assertSame(800, mb_strlen($brief['recommendation']));
    }

    public function test_cached_brief_is_rendered_without_calling_the_model(): void
    {
        $run = $this->finishedRun();
        $analytics = app(ReportAnalytics::class);
        Cache::put($analytics->cacheKey($run, $analytics->forRun($run)), ['summary' => 'Dari cache', 'recommendation' => 'Tetap'], now()->addDay());
        $model = $this->mock(ModelClient::class);
        $model->shouldNotReceive('decide');

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])
            ->assertSee('Dari cache')
            ->assertSee('Tetap')
            ->assertDontSee(__('analytics.generate'))
            ->call('generate');
    }

    public function test_brief_text_is_escaped(): void
    {
        $run = $this->finishedRun();
        $this->expectModelAnswer(['summary' => '<script>alert(1)</script>', 'recommendation' => '<b>bold</b>']);

        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])
            ->call('generate')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_generation_is_rate_limited_per_user(): void
    {
        $run = $this->finishedRun();
        $user = $run->project->user;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            RateLimiter::hit('qa-brief:'.$user->id);
        }
        $model = $this->mock(ModelClient::class);
        $model->shouldNotReceive('decide');

        Livewire::actingAs($user)->test(ReportBrief::class, ['runId' => $run->id])
            ->call('generate')
            ->assertHasErrors('brief')
            ->assertSee(__('analytics.limit'));
    }
}
