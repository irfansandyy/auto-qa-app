<?php

namespace Tests\Unit;

use App\Services\BrowserWorker;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class BrowserWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('autoqa.browser_worker_url', 'http://127.0.0.1:3001');
        config()->set('autoqa.browser_worker_token', str_repeat('a', 32));
        Http::preventStrayRequests();
    }

    public function test_starts_an_authenticated_session_in_the_selected_mode(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions' => Http::response(['session_id' => 'session-1', 'snapshot' => ['url' => 'http://localhost:8080/']], 201)]);

        $result = (new BrowserWorker)->start('http://localhost:8080/', 'local');

        $this->assertSame('session-1', $result['session_id']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32))
            && $request['url'] === 'http://localhost:8080/'
            && $request['mode'] === 'local');
    }

    public function test_configuration_readiness_does_not_send_health_requests(): void
    {
        Http::fake();

        $this->assertTrue((new BrowserWorker)->ready());
        Http::assertNothingSent();
    }

    public function test_automatic_session_requests_read_only_mode_and_exposes_the_first_preview(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions' => Http::response([
            'session_id' => 'session-1',
            'snapshot' => ['url' => 'http://localhost:8080/', 'document_status' => 200],
            'preview_artifact' => 'browser-abc-preview-1.png',
        ], 201)]);

        $result = (new BrowserWorker)->start('http://localhost:8080/', 'local', true);

        $this->assertSame('browser-abc-preview-1.png', $result['preview_artifact']);
        $this->assertSame(200, $result['snapshot']['document_status']);
        Http::assertSent(fn ($request) => $request['read_only'] === true && $request['mode'] === 'local');
    }

    public function test_health_reports_an_unavailable_worker(): void
    {
        Http::fake(['http://127.0.0.1:3001/health' => Http::failedConnection()]);

        $this->assertFalse((new BrowserWorker)->health()['ready']);
    }

    public function test_missing_token_does_not_send_a_request(): void
    {
        config()->set('autoqa.browser_worker_token', '');
        Http::fake();

        $this->assertFalse((new BrowserWorker)->ready());
        Http::assertNothingSent();
    }

    public function test_worker_policy_failure_is_preserved_for_the_user(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions' => Http::response(['error' => 'This local origin is not allowed by AUTOQA_LOCAL_TARGETS.'], 422)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('This local origin is not allowed by AUTOQA_LOCAL_TARGETS.');

        (new BrowserWorker)->start('http://localhost:9000/', 'local');
    }

    public function test_snapshot_unwraps_the_current_browser_state(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions/session-1' => Http::response(['snapshot' => ['title' => 'Registration', 'elements' => []]])]);

        $this->assertSame('Registration', (new BrowserWorker)->snapshot('session-1')['title']);
    }

    public function test_an_action_is_sent_once_without_retries(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions/session-1/action' => Http::response(['snapshot' => ['title' => 'Done'], 'assertion' => ['passed' => true]])]);

        $result = (new BrowserWorker)->act('session-1', ['tool' => 'assert_text', 'text' => 'Welcome']);

        $this->assertTrue($result['assertion']['passed']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:3001/sessions/session-1/action' && $request['tool'] === 'assert_text');
    }

    public function test_rejects_unsafe_session_references_before_sending_a_request(): void
    {
        Http::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid browser session reference.');

        (new BrowserWorker)->snapshot('../health');
    }

    public function test_rejects_evidence_path_traversal_returned_by_worker(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions/session-1/action' => Http::response(['artifact' => '../../secret.env', 'snapshot' => []])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe evidence filename');

        (new BrowserWorker)->screenshot('session-1');
    }

    public function test_rejects_a_non_image_preview_returned_by_the_worker(): void
    {
        Http::fake(['http://127.0.0.1:3001/sessions' => Http::response(['preview_artifact' => 'browser-session-trace.zip'], 201)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe evidence filename');

        (new BrowserWorker)->start('http://localhost:8080/', 'local', true);
    }

    public function test_gemini_turn_gives_worker_fifteen_extra_seconds_to_serialize_timeouts(): void
    {
        $observedTimeout = null;
        Http::fake(['http://127.0.0.1:3001/internal/gemini-turn' => function ($request, array $options) use (&$observedTimeout) {
            $observedTimeout = $options['timeout'];

            return Http::response(['assistant' => null, 'calls' => []]);
        }]);

        (new BrowserWorker)->geminiTurn(['model' => 'gemini-4-hydrogen'], 180);

        $this->assertSame(195, $observedTimeout);
    }

    public function test_gemini_turn_streams_ndjson_events_and_returns_final_result(): void
    {
        $ndjson = implode("\n", [
            json_encode(['type' => 'heartbeat'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'thought', 'text' => 'Inspecting route sorting logic.'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'tool_call', 'name' => 'read_source', 'target' => 'app/Http/Controllers/HomeController.php'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'result', 'turn' => [
                'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"read_source","args":{"path":"app/Http/Controllers/HomeController.php"}}}]}',
                'calls' => [['name' => 'read_source', 'id' => null, 'arguments' => ['path' => 'app/Http/Controllers/HomeController.php']]],
                'thoughts' => 'Inspecting route sorting logic.',
            ]], JSON_THROW_ON_ERROR),
        ])."\n";

        Http::fake(['http://127.0.0.1:3001/internal/gemini-turn' => Http::response($ndjson, 200, ['Content-Type' => 'application/x-ndjson'])]);

        $events = [];
        $activeChecks = 0;
        $turn = (new BrowserWorker)->geminiTurn(
            ['model' => 'gemini-4-hydrogen', 'idle_timeout' => 120],
            480,
            function (array $event) use (&$events): void {
                $events[] = $event;
            },
            function () use (&$activeChecks): void {
                $activeChecks++;
            },
        );

        $this->assertSame('read_source', $turn['calls'][0]['name']);
        $this->assertSame(4, $activeChecks);
        $this->assertSame([
            ['type' => 'thought', 'text' => 'Inspecting route sorting logic.'],
            ['type' => 'tool_call', 'name' => 'read_source', 'target' => 'app/Http/Controllers/HomeController.php'],
        ], $events);
    }

    public function test_gemini_turn_aligns_stream_read_timeout_to_1200s_default_and_explicit_idle_timeout(): void
    {
        $observed = [];
        Http::fake(['http://127.0.0.1:3001/internal/gemini-turn' => function ($request, array $options) use (&$observed) {
            $observed[] = ['timeout' => $options['timeout'], 'read_timeout' => $options['read_timeout'] ?? null];

            return Http::response(
                json_encode(['type' => 'result', 'turn' => ['assistant' => null, 'calls' => []]], JSON_THROW_ON_ERROR)."\n",
                200,
                ['Content-Type' => 'application/x-ndjson'],
            );
        }]);

        $worker = new BrowserWorker;
        $worker->geminiTurn(['model' => 'gemini-4-hydrogen'], 1500, static function (): void {});
        $worker->geminiTurn(['model' => 'gemini-4-hydrogen', 'idle_timeout' => 1200], 1200, static function (): void {});
        $worker->geminiTurn(['model' => 'gemini-4-hydrogen', 'idle_timeout' => 5], 120, static function (): void {});

        $this->assertSame([
            ['timeout' => 1515, 'read_timeout' => 1215],
            ['timeout' => 1215, 'read_timeout' => 1215],
            ['timeout' => 135, 'read_timeout' => 30],
        ], $observed);
    }
}
