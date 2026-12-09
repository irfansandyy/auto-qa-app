<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\ModelClient;
use App\Services\RunActivityFeed;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LiveActivityStreamTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_streamed_ndjson_thoughts_persist_to_run_progress_feed_and_scrub_secrets(): void
    {
        Http::preventStrayRequests();
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['AIzaSyTestPoolKey1234567890123456'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);

        $user = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'repairing']);

        $ndjson = implode("\n", [
            json_encode(['type' => 'heartbeat'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'thought', 'text' => 'Inspecting HomeController orderBy query with password test-pass-secret-99.'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'result', 'turn' => [
                'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"read_source","args":{"path":"app/Http/Controllers/HomeController.php"}}}]}',
                'calls' => [['name' => 'read_source', 'id' => null, 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php']]],
                'thoughts' => 'Inspecting HomeController orderBy query with password test-pass-secret-99.',
            ]], JSON_THROW_ON_ERROR),
        ])."\n";

        Http::fake(['http://127.0.0.1:8811/internal/gemini-turn' => Http::response($ndjson, 200, ['Content-Type' => 'application/x-ndjson'])]);

        Context::scope(function () use ($user): void {
            app(RunActivityFeed::class)->reset();
            $model = app(ModelClient::class)->forUser($user);
            $model->toolTurn('Repair', '{}', [], [], microtime(true) + 300, static fn () => null);
        }, hidden: [
            'qa_run_id' => $run->id,
            'qa_tool_stage' => 'repair_tool_turn',
            'qa_redacted_secrets' => ['test-pass-secret-99'],
        ]);

        $fresh = $run->fresh();
        $feed = $fresh->report['progress']['feed'] ?? [];
        $this->assertCount(1, $feed);
        $this->assertSame('thinking', $feed[0]['kind']);
        $this->assertSame('done', $feed[0]['status']);
        $this->assertStringContainsString('[redacted]', $feed[0]['thought']);
        $this->assertStringNotContainsString('test-pass-secret-99', json_encode($fresh->report, JSON_THROW_ON_ERROR));
    }

    public function test_live_activity_endpoint_enforces_ownership_and_returns_structured_feed(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        $run = QaRun::factory()->for($project)->create([
            'status' => 'repairing',
            'run_mode' => QaRun::CHECK_AND_FIX,
            'report' => [
                'progress' => [
                    'stage' => 'diagnosing_repairing',
                    'activity' => 'Thinking through root cause & fix',
                    'percent' => 76,
                    'feed' => [
                        [
                            'id' => 'act-1',
                            'kind' => 'tool',
                            'phase' => 'repair',
                            'status' => 'done',
                            'title' => 'Read file',
                            'target' => 'app/Http/Controllers/HomeController.php',
                            'detail' => 'L1 · 64 lines',
                            'duration_ms' => 180,
                        ],
                        [
                            'id' => 'act-2',
                            'kind' => 'thinking',
                            'phase' => 'repair',
                            'status' => 'running',
                            'title' => 'Thinking through root cause & fix',
                            'model' => 'gemini-4-hydrogen',
                            'thought' => 'Checking date column sorting in index action.',
                            'started_at' => now()->subSeconds(5)->toIso8601String(),
                        ],
                    ],
                ],
            ],
        ]);

        $this->actingAs($intruder)
            ->get(route('runs.activity', $run))
            ->assertNotFound();

        $response = $this->actingAs($owner)
            ->getJson(route('runs.activity', $run))
            ->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertJsonPath('run_id', $run->id)
            ->assertJsonPath('status', 'repairing')
            ->assertJsonPath('finished', false)
            ->assertJsonPath('progress.percent', 76)
            ->assertJsonPath('progress.feed.0.title', 'Read file')
            ->assertJsonPath('progress.feed.1.kind', 'thinking')
            ->assertJsonPath('progress.feed.1.model', 'gemini-4-hydrogen');
    }

    public function test_completed_run_renders_collapsible_model_activity_ledger_without_live_poller(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create([
            'status' => 'completed',
            'finished_at' => now(),
            'report' => [
                'summary' => 'Verified completed run.',
                'agent_feed' => [
                    [
                        'id' => 'act-1',
                        'kind' => 'thinking',
                        'phase' => 'repair',
                        'status' => 'done',
                        'title' => 'Thinking through root cause & fix',
                        'model' => 'gemini-4-hydrogen',
                        'thought' => 'Sorting DESC fixes newest-first ordering.',
                        'duration_ms' => 11_000,
                    ],
                    [
                        'id' => 'act-2',
                        'kind' => 'tool',
                        'phase' => 'repair',
                        'status' => 'done',
                        'title' => 'Read file',
                        'target' => 'app/Http/Controllers/HomeController.php',
                        'detail' => 'L1 · 64 lines',
                        'duration_ms' => 240,
                    ],
                ],
            ],
        ]);

        $this->actingAs($user);

        Livewire::test(Dashboard::class, [
            'projectSlug' => $project->slug,
            'section' => 'runs',
            'runId' => $run->publicReference(),
        ])
            ->assertDontSee('wire:poll.3s="refreshRunStatus"', false)
            ->assertDontSee('class="run-progress-panel"', false)
            ->assertSee('agent-trace-details')
            ->assertSee(__('ui.run_progress.agent.heading'))
            ->assertSee(__('ui.run_progress.agent.thought_for', ['duration' => '11s']))
            ->assertSee('app/Http/Controllers/HomeController.php');
    }
}
