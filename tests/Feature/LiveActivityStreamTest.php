<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\BrowserWorker;
use App\Services\ModelClient;
use App\Services\QaAgent;
use App\Services\RunActivityFeed;
use App\Services\TargetPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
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
            ->assertSee('class="finding-section run-collapsible-section agent-trace-panel agent-trace-details"', false)
            ->assertSee('<details class="agent-thought-static" open>', false)
            ->assertSee(__('ui.run_progress.agent.heading'))
            ->assertSee(__('ui.run_progress.agent.thought_for', ['duration' => '11s']))
            ->assertSee('app/Http/Controllers/HomeController.php');
    }

    public function test_feed_preserves_over_forty_five_entries_and_over_five_thousand_char_thoughts(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'repairing']);

        $longThought = str_repeat("Paragraph of detailed root-cause analysis.\n\n", 140);
        $this->assertGreaterThan(5000, mb_strlen($longThought));

        $entries = Context::scope(function () use ($longThought): array {
            $feed = app(RunActivityFeed::class);
            $feed->reset();

            $thinkingId = $feed->startThinking('repair', 'Analyzing root cause', 'gemini-4-hydrogen');
            $feed->updateThinking($thinkingId, $longThought);
            $feed->updateResponse($thinkingId, "### Next step\nCalling `read_source`.");
            $feed->finishThinking($thinkingId, $longThought, 'done', null, "### Next step\nCalling `read_source`.");

            for ($i = 1; $i <= 48; $i++) {
                $toolId = $feed->startTool('repair', 'Read file', "app/Models/Model{$i}.php");
                $feed->finishTool($toolId, 'done', "L1 · {$i} lines");
            }

            return $feed->entries();
        }, hidden: ['qa_run_id' => $run->id]);

        $this->assertCount(49, $entries);
        $this->assertGreaterThan(5000, mb_strlen($entries[0]['thought']));
        $this->assertSame("### Next step\nCalling `read_source`.", $entries[0]['response']);

        $fresh = $run->fresh();
        $this->assertCount(49, $fresh->report['progress']['feed'] ?? []);
        $this->assertCount(49, $fresh->progressSummary()['feed']);

        $finalized = RunActivityFeed::finalizeEntries($fresh->report['progress']['feed']);
        $this->assertCount(49, $finalized);
    }

    public function test_tool_turn_streams_assistant_text_and_preserves_partial_thoughts_on_error(): void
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

        $successNdjson = implode("\n", [
            json_encode(['type' => 'thought', 'text' => 'Checking controller query'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'assistant_text', 'text' => 'Opening **HomeController** now.'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'result', 'turn' => [
                'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"read_source","args":{"path":"app/Http/Controllers/HomeController.php"}}}]}',
                'calls' => [['name' => 'read_source', 'id' => null, 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php']]],
                'thoughts' => 'Checking controller query',
                'text' => 'Opening **HomeController** now.',
            ]], JSON_THROW_ON_ERROR),
        ])."\n";

        $errorNdjson = implode("\n", [
            json_encode(['type' => 'thought', 'text' => 'Partial thought before timeout'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'assistant_text', 'text' => 'Partial response before timeout'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'result', 'turn' => [
                'error' => ['status' => null, 'issue' => 'timeout'],
                'thoughts' => 'Partial thought before timeout',
                'text' => 'Partial response before timeout',
            ]], JSON_THROW_ON_ERROR),
        ])."\n";

        Http::fake([
            'http://127.0.0.1:8811/internal/gemini-turn' => Http::sequence()
                ->push($successNdjson, 200, ['Content-Type' => 'application/x-ndjson'])
                ->push($errorNdjson, 200, ['Content-Type' => 'application/x-ndjson']),
        ]);

        $entries = Context::scope(function () use ($user): array {
            app(RunActivityFeed::class)->reset();
            $model = app(ModelClient::class)->forUser($user);
            $first = $model->toolTurn('Repair', '{}', [], [], microtime(true) + 300, static fn () => null);
            try {
                $model->toolTurn('Repair', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'read_source', 'output' => ['ok' => true]]]]], [], microtime(true) + 25, static fn () => null);
                $this->fail('Expected timeout exception.');
            } catch (RuntimeException) {
            }

            return app(RunActivityFeed::class)->entries();
        }, hidden: ['qa_run_id' => $run->id, 'qa_tool_stage' => 'repair_tool_turn']);

        $this->assertCount(2, $entries);
        $this->assertSame('done', $entries[0]['status']);
        $this->assertSame('Checking controller query', $entries[0]['thought']);
        $this->assertSame('Opening **HomeController** now.', $entries[0]['response']);
        $this->assertSame('error', $entries[1]['status']);
        $this->assertSame('Timed out', $entries[1]['detail']);
        $this->assertSame('Partial thought before timeout', $entries[1]['thought']);
        $this->assertSame('Partial response before timeout', $entries[1]['response']);
    }

    public function test_compatible_tool_turn_extracts_reasoning_content_think_tags_and_anthropic_thinking(): void
    {
        Http::preventStrayRequests();
        $run = QaRun::factory()->create(['status' => 'repairing']);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'finish_reason' => 'tool_calls',
                        'message' => [
                            'role' => 'assistant',
                            'reasoning_content' => 'Inspecting OpenAI-compatible reasoning_content field.',
                            'content' => 'Preparing `search_source` call.',
                            'tool_calls' => [[
                                'id' => 'call_1',
                                'type' => 'function',
                                'function' => ['name' => 'search_source', 'arguments' => '{"query":"Home"}'],
                            ]],
                        ],
                    ]],
                ])
                ->push([
                    'choices' => [[
                        'finish_reason' => 'tool_calls',
                        'message' => [
                            'role' => 'assistant',
                            'content' => "<think>Checking inline think tag reasoning.</think>\nExecuting next tool.",
                            'tool_calls' => [[
                                'id' => 'call_2',
                                'type' => 'function',
                                'function' => ['name' => 'read_source', 'arguments' => '{"path":"routes/web.php"}'],
                            ]],
                        ],
                    ]],
                ]),
            'https://api.anthropic.com/v1/messages' => Http::response([
                'stop_reason' => 'tool_use',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Anthropic extended thinking block.'],
                    ['type' => 'text', 'text' => 'Reading routes file now.'],
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read_source', 'input' => ['path' => 'routes/web.php']],
                ],
            ]),
        ]);

        $openaiUser = new User(['model_provider' => 'openai', 'model_name' => 'gpt-4o', 'model_api_key' => 'sk-openai-test']);
        $anthropicUser = new User(['model_provider' => 'anthropic', 'model_name' => 'claude-sonnet-4-5', 'model_api_key' => 'sk-ant-test']);

        $entries = Context::scope(function () use ($openaiUser, $anthropicUser): array {
            $feed = app(RunActivityFeed::class);
            $feed->reset();

            $openai = app(ModelClient::class)->forUser($openaiUser);
            $openai->toolTurn('Repair', '{}', [], [], microtime(true) + 300, static fn () => null);
            $openai->toolTurn('Repair', '{}', [], [], microtime(true) + 300, static fn () => null);

            $anthropic = app(ModelClient::class)->forUser($anthropicUser);
            $anthropic->toolTurn('Repair', '{}', [], [], microtime(true) + 300, static fn () => null);

            return $feed->entries();
        }, hidden: ['qa_run_id' => $run->id, 'qa_tool_stage' => 'repair_tool_turn']);

        $this->assertCount(3, $entries);
        $this->assertSame('Inspecting OpenAI-compatible reasoning_content field.', $entries[0]['thought']);
        $this->assertSame('Preparing `search_source` call.', $entries[0]['response']);
        $this->assertSame('Checking inline think tag reasoning.', $entries[1]['thought']);
        $this->assertSame('Executing next tool.', $entries[1]['response']);
        $this->assertSame('Anthropic extended thinking block.', $entries[2]['thought']);
        $this->assertSame('Reading routes file now.', $entries[2]['response']);
    }

    public function test_cancelled_and_failed_runs_persist_and_finalize_agent_feed(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->local()->create(['user_id' => $operator->id, 'repository_url' => null, 'website_url' => 'http://127.0.0.1:8080']);

        $cancellableRun = QaRun::factory()->for($project)->create([
            'status' => 'repairing',
            'report' => [
                'progress' => [
                    'feed' => [
                        [
                            'id' => 'act-1',
                            'kind' => 'thinking',
                            'phase' => 'repair',
                            'status' => 'running',
                            'title' => 'Thinking through root cause & fix',
                            'thought' => 'Partial analysis before user cancelled.',
                            'started_at' => now()->subSeconds(4)->toIso8601String(),
                        ],
                    ],
                ],
            ],
        ]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $cancellableRun->id)
            ->assertHasNoErrors();

        $cancellableRun->refresh();
        $this->assertSame('cancelled', $cancellableRun->status);
        $this->assertSame('error', $cancellableRun->report['agent_feed'][0]['status']);
        $this->assertSame('Cancelled', $cancellableRun->report['agent_feed'][0]['detail']);
        $this->assertSame('Partial analysis before user cancelled.', $cancellableRun->report['agent_feed'][0]['thought']);

        $failingRun = QaRun::factory()->for($project)->create(['status' => 'queued', 'automatic' => true]);
        $this->mock(TargetPolicy::class, function (MockInterface $mock): void {
            $mock->shouldReceive('assertAllowed')->once();
        });
        $this->mock(BrowserWorker::class, function (MockInterface $mock): void {
            $mock->shouldReceive('start')->once()->andReturnUsing(function (): array {
                $feed = app(RunActivityFeed::class);
                $id = $feed->startThinking('browser', 'Planning live website inspection', 'gemini-4-hydrogen');
                $feed->updateThinking($id, 'Inspecting initial page before worker crash.');

                throw new RuntimeException('Worker connection dropped.');
            });
        });

        app(QaAgent::class)->run($failingRun->id);

        $failingRun->refresh();
        $this->assertSame('failed', $failingRun->status);
        $this->assertCount(1, $failingRun->report['agent_feed'] ?? []);
        $this->assertSame('error', $failingRun->report['agent_feed'][0]['status']);
        $this->assertSame('Inspecting initial page before worker crash.', $failingRun->report['agent_feed'][0]['thought']);
    }

    public function test_open_post_run_activity_renders_safe_markdown_and_falls_back_to_progress_feed(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create([
            'status' => 'failed',
            'finished_at' => now(),
            'report' => [
                'summary' => 'Run failed mid-stream.',
                'progress' => [
                    'feed' => [
                        [
                            'id' => 'act-1',
                            'kind' => 'thinking',
                            'phase' => 'repair',
                            'status' => 'error',
                            'detail' => 'Timed out',
                            'title' => 'Thinking through root cause & fix',
                            'model' => 'gemini-4-hydrogen',
                            'thought' => "### Diagnosis\n\nCheck `snake_case_name` and <script>alert(1)</script> [safe](https://example.com) [bad](javascript:alert(1)).",
                            'response' => "**Proposed step**\n\n1. Inspect controller",
                            'duration_ms' => 7000,
                        ],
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
            ->assertSee('class="finding-section run-collapsible-section agent-trace-panel agent-trace-details"', false)
            ->assertSee('<details class="agent-thought-static" open>', false)
            ->assertSee('<h4 class="agent-md-h">Diagnosis</h4>', false)
            ->assertSee('<code>snake_case_name</code>', false)
            ->assertSee('<a href="https://example.com" target="_blank" rel="noopener noreferrer">safe</a>', false)
            ->assertSee('<strong>Proposed step</strong>', false)
            ->assertSee('<ol><li>Inspect controller</li></ol>', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('href="javascript:', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_activity_ledger_shows_non_error_fallback_details_skips_empty_details_and_collapses_long_feeds(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();

        $feed = [
            [
                'id' => 'act-1',
                'kind' => 'thinking',
                'phase' => 'browser',
                'status' => 'done',
                'title' => 'Planning live website inspection',
                'model' => 'gemini-4-hydrogen',
                'detail' => 'Model busy (503) — switching model',
                'duration_ms' => 4_000,
            ],
            [
                'id' => 'act-2',
                'kind' => 'thinking',
                'phase' => 'browser',
                'status' => 'done',
                'title' => 'Thinking through next browser action',
                'model' => 'gemini-3.8-flash',
                'detail' => 'Daily limit reached — switching key',
                'thought' => 'Older reasoning that should start collapsed in a long feed.',
                'duration_ms' => 2_000,
            ],
        ];
        for ($i = 3; $i <= 12; $i++) {
            $feed[] = [
                'id' => 'act-'.$i,
                'kind' => 'tool',
                'phase' => 'browser',
                'status' => 'done',
                'title' => 'Inspect page '.$i,
                'duration_ms' => 300,
            ];
        }
        $feed[] = [
            'id' => 'act-13',
            'kind' => 'thinking',
            'phase' => 'repair',
            'status' => 'done',
            'title' => 'Thinking through root cause & fix',
            'model' => 'gemini-4-hydrogen',
            'thought' => 'Latest thought entry should stay expanded by default.',
            'duration_ms' => 5_000,
        ];

        $run = QaRun::factory()->for($project)->create([
            'status' => 'completed',
            'finished_at' => now(),
            'report' => [
                'summary' => 'Completed with model rotation.',
                'agent_feed' => $feed,
            ],
        ]);

        $this->actingAs($user);

        Livewire::test(Dashboard::class, [
            'projectSlug' => $project->slug,
            'section' => 'runs',
            'runId' => $run->publicReference(),
        ])
            ->assertSee('<div class="agent-thought-row">', false)
            ->assertSee('agent-item-detail-warning')
            ->assertSee('Model busy (503) — switching model')
            ->assertSee('Daily limit reached — switching key')
            ->assertSee('<details class="agent-thought-static">', false)
            ->assertSee('<details class="agent-thought-static" open>', false)
            ->assertSee(__('ui.run_progress.agent.expand_all'));

        $activeRun = QaRun::factory()->for($project)->create([
            'status' => 'testing',
            'report' => ['progress' => ['stage' => 'scanning_website', 'activity' => 'Running', 'percent' => 30, 'feed' => []]],
        ]);

        Livewire::test(Dashboard::class, [
            'projectSlug' => $project->slug,
            'section' => 'runs',
            'runId' => $activeRun->publicReference(),
        ])
            ->assertSee('x-show="item.detail"', false)
            ->assertSee(':class="detailClass(item)"', false)
            ->assertSee('class="agent-thought-row"', false);
    }
}
