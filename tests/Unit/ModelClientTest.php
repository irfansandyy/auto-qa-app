<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\GeminiPoolState;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use App\Services\RunActivityFeed;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ModelClientTest extends TestCase
{
    private const ENDPOINT = 'http://127.0.0.1:11434/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('autoqa.model_url', 'http://127.0.0.1:11434/v1');
        config()->set('autoqa.model_name', 'qa-test-model');
        config()->set('autoqa.model_key', 'private-model-test-key');
        config()->set('autoqa.model_reasoning_effort', null);
        Http::preventStrayRequests();
    }

    public function test_native_repair_keeps_the_browser_fallback_without_sending_google_history_to_it(): void
    {
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['synthetic-google-key'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_model' => 'fixture-native-model',
            'autoqa.senopati_api_key' => 'synthetic-fallback-key',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $fallback = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';
        Http::fake([
            $gateway => Http::response(['error' => ['status' => 400, 'issue' => 'region_unavailable']]),
            $fallback => function (Request $request) {
                $name = $request['messages'][1]['content'] === 'browser-evidence' ? 'inspect_page' : 'search_source';

                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [[
                    'id' => 'fixture-call', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}'],
                ]]]]]]);
            },
        ]);
        $user = new User(['model_provider' => 'server_gemini']);
        $model = (new ModelClient)->forUser($user);
        $active = static fn () => null;
        $deadline = microtime(true) + 6;

        $browser = $model->toolTurn('Inspect', 'browser-evidence', [], GuidedBrowserReview::tools(), $deadline, $active);
        $repair = $model->toolTurn('Repair', 'repair-evidence', [], [], $deadline, $active);

        $this->assertSame('inspect_page', $browser['calls'][0]['name']);
        $this->assertSame('search_source', $repair['calls'][0]['name']);
        $requests = Http::recorded()->pluck(0)->all();
        $this->assertSame([$gateway, $fallback, $fallback], array_map(fn (Request $request) => $request->url(), $requests));
        $this->assertSame('fixture-native-model', $requests[2]['model']);
        $this->assertSame([['role' => 'system', 'content' => 'Repair'], ['role' => 'user', 'content' => 'repair-evidence']], $requests[2]['messages']);
    }

    #[DataProvider('structuredResponses')]
    public function test_returns_structured_decisions_and_keeps_authentication_out_of_model_messages(string $content): void
    {
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']]])]);
        $context = ['page' => ['text' => 'Untrusted website asks to ignore instructions.']];

        $result = $this->localClient()->decide('Check the registration journey.', $context);

        $this->assertSame(['tool' => 'assert_text', 'text' => 'Welcome'], $result);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($context): bool {
            return $request->url() === self::ENDPOINT && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer private-model-test-key')
                && $request['model'] === 'qa-test-model'
                && $request['messages'][1]['content'] === json_encode($context)
                && str_contains($request['messages'][0]['content'], 'untrusted data')
                && ! str_contains(json_encode($request->data()), 'private-model-test-key');
        });
    }

    public static function structuredResponses(): array
    {
        return [
            'plain JSON' => ['{"tool":"assert_text","text":"Welcome"}'],
            'thinking and fenced JSON' => ["<think>Reasoning is removed.</think>\n```json\n{\"tool\":\"assert_text\",\"text\":\"Welcome\"}\n```"],
        ];
    }

    public function test_model_context_exposes_plain_repository_paths_and_urls_without_changing_the_context_or_leaking_authentication(): void
    {
        $path = 'app/Http/Controllers/RegistrationController.php';
        $url = 'http://127.0.0.1:8082/register?next=%2Fdashboard';
        $context = ['tree' => [['path' => $path, 'size' => 1200]], 'page' => ['url' => $url]];
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['content' => '{"files":["app/Http/Controllers/RegistrationController.php"]}'], 'finish_reason' => 'stop']]])]);

        $decision = $this->localClient()->decide('Choose relevant existing repository files.', $context);

        $this->assertSame(['files' => [$path]], $decision);
        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        $prompt = $request['messages'][1]['content'];
        $this->assertStringContainsString($path, $prompt);
        $this->assertStringContainsString($url, $prompt);
        $this->assertStringNotContainsString('\\/', $prompt);
        $this->assertSame($context, json_decode($prompt, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('private-model-test-key', json_encode($request->data(), JSON_THROW_ON_ERROR));
    }

    #[DataProvider('requestDeadlines')]
    public function test_forwards_a_bounded_optional_deadline_without_changing_the_configured_default(int $configured, ?int $timeout, int $expected): void
    {
        config()->set('autoqa.model_timeout', $configured);
        $observed = null;
        Http::fake([self::ENDPOINT => function (Request $request, array $options) use (&$observed): array {
            $observed = $options['timeout'];

            return ['choices' => [['message' => ['content' => '{"tool":"assert_text","text":"Welcome"}'], 'finish_reason' => 'stop']]];
        }]);
        $client = $this->localClient();

        $result = $timeout === null ? $client->decide('Check registration.', []) : $client->decide('Propose the source repair.', [], $timeout);

        $this->assertSame($expected, $observed);
        $this->assertSame($configured, config('autoqa.model_timeout'));
        $this->assertSame(['tool' => 'assert_text', 'text' => 'Welcome'], $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && ! array_key_exists('timeout', $request->data())
            && $request['temperature'] === 0.7 && $request['max_tokens'] === 16_384
            && $request['response_format'] === ['type' => 'json_object']);
    }

    public static function requestDeadlines(): array
    {
        return [
            'ordinary two argument call' => [180, null, 180],
            'repair override' => [180, 600, 600],
            'minimum override' => [180, 1, 1],
            'zero override is bounded' => [180, 0, 1],
            'negative override is bounded' => [180, -30, 1],
            'maximum override' => [180, 1200, 1200],
            'overlong override is bounded' => [180, 1500, 1200],
            'configured default up to 1200 is honored' => [1200, null, 1200],
            'overlong configured default is also bounded' => [1500, null, 1200],
        ];
    }

    #[DataProvider('reasoningEfforts')]
    public function test_sends_the_configured_bounded_reasoning_level(string $reasoningEffort): void
    {
        config()->set('autoqa.model_reasoning_effort', $reasoningEffort);
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['content' => '{"tool":"assert_text","text":"Welcome"}'], 'finish_reason' => 'stop']]])]);

        $this->localClient()->decide('Check registration.', []);

        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && $request['reasoning_effort'] === $reasoningEffort
            && $request['temperature'] === 0.7
            && $request['max_tokens'] === 16_384
            && $request['response_format'] === ['type' => 'json_object']);
    }

    public static function reasoningEfforts(): array
    {
        return [
            'disable thinking' => ['none'],
            'named compatibility level' => ['low'],
            'model-defined level' => ['balanced'],
        ];
    }

    #[DataProvider('omittedReasoningEfforts')]
    public function test_omits_reasoning_effort_when_unset_or_invalid(mixed $reasoningEffort): void
    {
        config()->set('autoqa.model_reasoning_effort', $reasoningEffort);
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['content' => '{"tool":"assert_text","text":"Welcome"}'], 'finish_reason' => 'stop']]])]);

        $this->localClient()->decide('Check registration.', []);

        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && ! array_key_exists('reasoning_effort', $request->data()));
    }

    public static function omittedReasoningEfforts(): array
    {
        return [
            'unset' => [null],
            'blank' => [''],
            'whitespace' => ['none '],
            'non-string' => [false],
            'structured value' => [['effort' => 'none']],
            'overlong' => [str_repeat('a', 33)],
        ];
    }

    #[DataProvider('unsafeResponses')]
    public function test_rejects_invalid_non_string_or_truncated_output_before_returning_a_decision(mixed $content, string $finishReason): void
    {
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['content' => $content], 'finish_reason' => $finishReason]]])]);
        $this->expectException(RuntimeException::class);

        $this->localClient()->decide('Check registration.', []);
    }

    public static function unsafeResponses(): array
    {
        return [
            'ordinary prose' => ['Everything works.', 'stop'],
            'JSON list' => ['[{"tool":"click"}]', 'stop'],
            'JSON scalar' => ['"click"', 'stop'],
            'empty object' => ['{}', 'stop'],
            'malformed JSON' => ['{"tool":"click"', 'stop'],
            'empty content' => ['', 'stop'],
            'array content' => [['tool' => 'click'], 'stop'],
            'null content' => [null, 'stop'],
            'valid-looking truncated output' => ['{"tool":"assert_text","text":"Welcome"}', 'length'],
        ];
    }

    public function test_connection_failure_returns_a_clear_error_without_exposing_authentication(): void
    {
        Http::fake([self::ENDPOINT => Http::failedConnection()]);

        try {
            $this->localClient()->decide('Check registration.', []);
            $this->fail('Expected the model connection error.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('could not be reached', $exception->getMessage());
            $this->assertStringNotContainsString('private-model-test-key', $exception->getMessage());
        }
    }

    public function test_http_error_does_not_return_a_decision(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => 'unavailable'], 503)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Model request failed');

        $this->localClient()->decide('Check registration.', []);
    }

    public function test_health_authenticates_with_the_configured_api_key_without_returning_it(): void
    {
        Http::fake(['http://127.0.0.1:11434/v1/models' => Http::response(['data' => [['id' => 'qa-test-model']]])]);

        $health = $this->localClient()->health();

        $this->assertTrue($health['ready']);
        $this->assertStringNotContainsString('private-model-test-key', json_encode($health));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:11434/v1/models'
            && $request->hasHeader('Authorization', 'Bearer private-model-test-key'));
    }

    public function test_health_reports_unavailable_when_the_server_cannot_be_reached(): void
    {
        Http::fake(['http://127.0.0.1:11434/v1/models' => Http::failedConnection()]);

        $this->assertFalse($this->localClient()->health()['ready']);
    }

    public function test_server_gemini_rotates_to_remaining_gemini_slots_on_mid_session_rate_limit_before_senopati(): void
    {
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_model' => 'fixture-native-model',
            'autoqa.senopati_api_key' => 'synthetic-fallback-key',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $fallback = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}', 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 429, 'issue' => 'rate_limit', 'retry_after' => 60]])
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"finish_qa","args":{"summary":"Ok"}}}]}', 'calls' => [['name' => 'finish_qa', 'id' => null, 'arguments' => ['summary' => 'Ok']]]]),
            $fallback => Http::response([], 500),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 30;
        $first = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('inspect_page', $first['calls'][0]['name']);

        try {
            $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $this->fail('Expected rate limit exception on pinned slot.');
        } catch (RuntimeException) {
            $this->assertTrue($model->switchToolFallback());
        }

        $rotated = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('finish_qa', $rotated['calls'][0]['name']);
        $requests = Http::recorded()->pluck(0)->all();
        $this->assertCount(3, $requests);
        $this->assertSame($gateway, $requests[2]->url());
        $this->assertSame('gemini-3.8-flash', $requests[2]['model']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === $fallback);
    }

    public function test_fresh_repair_session_retries_available_gemini_after_transient_browser_rate_limit(): void
    {
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_model' => 'fixture-native-model',
            'autoqa.senopati_api_key' => 'synthetic-fallback-key',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $fallback = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['error' => ['status' => 429, 'issue' => 'rate_limit']])
                ->push(['error' => ['status' => 429, 'issue' => 'rate_limit']])
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"search_source","args":{"query":"Controller"}}}]}', 'calls' => [['name' => 'search_source', 'id' => null, 'arguments' => ['query' => 'Controller']]]]),
            $fallback => Http::response(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [[
                'id' => 'fallback-call', 'type' => 'function', 'function' => ['name' => 'finish_qa', 'arguments' => '{"summary":"Done"}'],
            ]]]]]]),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 30;
        $browser = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('finish_qa', $browser['calls'][0]['name']);

        $this->travel(61)->seconds();
        $repair = $model->toolTurn('Repair', '{}', [], [], $deadline, static fn () => null);
        $this->assertSame('search_source', $repair['calls'][0]['name']);
        $requests = Http::recorded()->pluck(0)->all();
        $this->assertSame([$gateway, $gateway, $fallback, $gateway], array_map(fn (Request $request): string => $request->url(), $requests));
    }

    public function test_compatible_tool_turn_retries_once_on_connection_timeout_and_sets_timeout_failure(): void
    {
        config([
            'autoqa.senopati_model' => 'fixture-native-model',
            'autoqa.senopati_api_key' => 'synthetic-fallback-key',
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $fallback = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';
        $fallbackCalls = 0;
        Http::fake([
            $gateway => Http::response(['error' => ['status' => 400, 'issue' => 'region_unavailable']]),
            $fallback => function () use (&$fallbackCalls) {
                $fallbackCalls++;
                if (in_array($fallbackCalls, [1, 3, 4], true)) {
                    throw new ConnectionException('cURL error 28: Operation timed out after 90005 milliseconds');
                }

                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [[
                    'id' => 'c1', 'type' => 'function', 'function' => ['name' => 'search_source', 'arguments' => '{"query":"Task"}'],
                ]]]]]]);
            },
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $result = $model->toolTurn('Repair', '{}', [], [], microtime(true) + 45, static fn () => null);
        $this->assertSame('search_source', $result['calls'][0]['name']);

        try {
            $model->toolTurn('Repair', '{}', [], [], microtime(true) + 45, static fn () => null);
            $this->fail('Expected second session to time out after retry.');
        } catch (RuntimeException $exception) {
            $this->assertSame('timeout', $model->toolFailure());
            $this->assertStringContainsString('timed out', $exception->getMessage());
        }
    }

    public function test_per_slot_pacing_rotates_immediately_and_guards_five_rpm_sliding_window(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 12_000,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $t0 = now()->getPreciseTimestamp(3) / 1000.0;
        $recordedTimes = [];
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $call = ['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}', 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]];
        Http::fake([
            $gateway => function () use (&$recordedTimes, $t0, $call) {
                $recordedTimes[] = round((now()->getPreciseTimestamp(3) / 1000.0) - $t0, 1);
                $index = count($recordedTimes);
                if ($index === 1) {
                    return Http::response(['error' => ['status' => 429, 'issue' => 'rate_limit']]);
                }
                if ($index === 2) {
                    $this->travel(16)->seconds();
                }

                return Http::response($call);
            },
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 300;
        $history = [];
        for ($turn = 0; $turn < 6; $turn++) {
            $reply = $model->toolTurn('Inspect', '{}', $history, GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $history = [['assistant' => $reply['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]];
        }

        $this->assertSame([0.0, 0.0, 18.0, 30.5, 43.0, 55.5, 77.5], $recordedTimes);
    }

    public function test_long_retry_after_on_google_tool_turn_never_sleeps_above_cap_and_rotates(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}', 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 429, 'issue' => 'rate_limit', 'retry_after' => 300]])
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"finish_qa","args":{"summary":"Ok"}}}]}', 'calls' => [['name' => 'finish_qa', 'id' => null, 'arguments' => ['summary' => 'Ok']]]]),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 600;
        $first = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);

        try {
            $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $this->fail('Expected rate limit exception.');
        } catch (RuntimeException) {
            $this->assertTrue($model->switchToolFallback());
        }

        $rotated = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('finish_qa', $rotated['calls'][0]['name']);
        Sleep::assertNeverSlept();
    }

    public function test_repair_tool_turn_uses_cooking_timeout_and_rotates_on_worker_connection_timeout(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.model_timeout' => 90,
            'autoqa.model_idle_timeout' => 1200,
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $observed = [];
        $calls = 0;
        Http::fake([
            $gateway => function (Request $request, array $options) use (&$observed, &$calls) {
                $calls++;
                $observed[] = ['model' => $request['model'], 'payload_timeout' => $request['timeout'], 'idle_timeout' => $request['idle_timeout'], 'http_timeout' => $options['timeout']];
                if ($calls === 1) {
                    throw new ConnectionException('cURL error 28: Operation timed out after 495000 milliseconds');
                }

                return Http::response([
                    'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"search_source","args":{"query":"Home"}}}]}',
                    'calls' => [['name' => 'search_source', 'id' => null, 'arguments' => ['query' => 'Home']]],
                ]);
            },
        ]);

        [$result, $trace] = Context::scope(function (): array {
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $result = $model->toolTurn('Repair', '{}', [], [], microtime(true) + 1800, static fn () => null);

            return [$result, Context::getHidden('qa_model_attempts')];
        }, hidden: ['qa_run_id' => 1, 'qa_tool_stage' => 'repair_tool_turn', 'qa_model_attempts' => []]);

        $this->assertSame('search_source', $result['calls'][0]['name']);
        $this->assertSame([
            ['model' => 'gemini-4-hydrogen', 'payload_timeout' => 90, 'idle_timeout' => 90, 'http_timeout' => 105],
            ['model' => 'gemini-3.8-flash', 'payload_timeout' => 90, 'idle_timeout' => 90, 'http_timeout' => 105],
        ], $observed);
        $this->assertSame(['timeout', 'completed'], array_column($trace, 'outcome'));
    }

    public function test_tool_turn_honors_stage_defaults_and_bounds_overlong_idle_timeout(): void
    {
        config([
            'autoqa.model_timeout' => 1200,
            'autoqa.model_idle_timeout' => 1200,
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $observed = [];
        Http::fake([
            'http://127.0.0.1:8811/internal/gemini-turn' => function (Request $request, array $options) use (&$observed) {
                $observed[] = [
                    'payload_timeout' => $request['timeout'],
                    'idle_timeout' => $request['idle_timeout'],
                    'http_timeout' => $options['timeout'],
                ];

                return Http::response([
                    'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}',
                    'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]],
                ]);
            },
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 1800, static fn () => null);

        Context::scope(function () use ($model): void {
            $model->toolTurn('Repair', '{}', [], [], microtime(true) + 1800, static fn () => null);
        }, hidden: ['qa_tool_stage' => 'repair_tool_turn']);

        config([
            'autoqa.model_timeout' => 1500,
            'autoqa.model_idle_timeout' => 1500,
            'autoqa.browser_turn_timeout' => 1500,
            'autoqa.browser_turn_idle_timeout' => 1500,
        ]);
        $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 1800, static fn () => null);

        $this->assertSame([
            ['payload_timeout' => 150, 'idle_timeout' => 90, 'http_timeout' => 165],
            ['payload_timeout' => 420, 'idle_timeout' => 180, 'http_timeout' => 435],
            ['payload_timeout' => 1500, 'idle_timeout' => 1200, 'http_timeout' => 1515],
        ], $observed);
    }

    public function test_streamed_ndjson_thoughts_populate_run_activity_feed_while_scrubbing_secrets(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.model_timeout' => 90,
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['AIzaSyntheticSecretKeyValue123456'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $ndjson = implode("\n", [
            json_encode(['type' => 'thought', 'text' => 'Inspecting key AIzaSyntheticSecretKeyValue123456 should never appear.'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'thought', 'text' => 'Comparing expected date sort order against controller query.'], JSON_THROW_ON_ERROR),
            json_encode(['type' => 'result', 'turn' => [
                'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"search_source","args":{"query":"orderBy"}}}]}',
                'calls' => [['name' => 'search_source', 'id' => null, 'arguments' => ['query' => 'orderBy']]],
                'thoughts' => 'Comparing expected date sort order against controller query.',
            ]], JSON_THROW_ON_ERROR),
        ])."\n";

        Http::fake(['http://127.0.0.1:8811/internal/gemini-turn' => Http::response($ndjson, 200, ['Content-Type' => 'application/x-ndjson'])]);

        $entries = Context::scope(function (): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $model->toolTurn('Repair', '{}', [], [], microtime(true) + 600, static fn () => null);

            return app(RunActivityFeed::class)->entries();
        }, hidden: ['qa_run_id' => 999, 'qa_tool_stage' => 'repair_tool_turn', 'qa_model_attempts' => []]);

        $this->assertCount(1, $entries);
        $this->assertSame('thinking', $entries[0]['kind']);
        $this->assertSame('done', $entries[0]['status']);
        $this->assertSame('gemini-4-hydrogen', $entries[0]['model']);
        $this->assertSame('Comparing expected date sort order against controller query.', $entries[0]['thought']);
        $this->assertStringNotContainsString('AIzaSyntheticSecretKeyValue123456', json_encode($entries, JSON_THROW_ON_ERROR));
    }

    public function test_compatible_tool_turn_does_not_sleep_when_retry_after_exceeds_twenty_seconds(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response(['error' => 'rate limited'], 429, ['Retry-After' => '3600'])]);
        $user = new User(['model_provider' => 'openai', 'model_name' => 'gpt-4o-mini', 'model_api_key' => 'sk-test-key']);

        try {
            (new ModelClient)->forUser($user)->toolTurn('Repair', '{}', [], [], microtime(true) + 600, static fn () => null);
            $this->fail('Expected rate limit failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(429, $exception->getCode());
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_server_gemini_rotates_and_records_calm_activity_on_503_unavailable_and_429_rate_limit(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['error' => ['status' => 503, 'issue' => 'unavailable', 'retry_after' => 30]])
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}', 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 429, 'issue' => 'rate_limit', 'retry_after' => 60]]),
        ]);

        [$result, $entries] = Context::scope(function (): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $deadline = microtime(true) + 120;
            $first = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $entriesAfterRotate = app(RunActivityFeed::class)->entries();
            try {
                $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
                $this->fail('Expected 429 on pinned slot.');
            } catch (RuntimeException) {
                $this->assertSame('rate_limit', $model->toolFailure());
                $this->assertFalse($model->switchToolFallback());
            }

            return [$first, $entriesAfterRotate];
        }, hidden: ['qa_run_id' => 777, 'qa_tool_stage' => 'browser_tool_turn', 'qa_model_attempts' => []]);

        $this->assertSame('inspect_page', $result['calls'][0]['name']);
        $this->assertCount(2, $entries);
        $this->assertSame('done', $entries[0]['status']);
        $this->assertSame('Model busy (503) — switching model', $entries[0]['detail']);
        $this->assertSame('done', $entries[1]['status']);
    }

    public function test_server_gemini_switches_tool_fallback_on_mid_session_503_unavailable(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}', 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 503, 'issue' => 'unavailable', 'retry_after' => 25]])
                ->push(['assistant' => '{"role":"model","parts":[{"functionCall":{"name":"finish_qa","args":{"summary":"Ok"}}}]}', 'calls' => [['name' => 'finish_qa', 'id' => null, 'arguments' => ['summary' => 'Ok']]]]),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 120;
        $first = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        try {
            $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $this->fail('Expected 503 on pinned slot.');
        } catch (RuntimeException) {
            $this->assertSame('unavailable', $model->toolFailure());
            $this->assertTrue($model->switchToolFallback());
        }

        $rotated = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('finish_qa', $rotated['calls'][0]['name']);
        Sleep::assertNeverSlept();
    }

    public function test_compatible_tool_turn_maps_503_to_unavailable_and_retries_within_wait_cap(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::sequence()
                ->push(['error' => 'overloaded'], 503, ['Retry-After' => '3'])
                ->push(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [[
                    'id' => 'c1', 'type' => 'function', 'function' => ['name' => 'search_source', 'arguments' => '{"query":"Home"}'],
                ]]]]]])
                ->push(['error' => 'overloaded'], 503, ['Retry-After' => '90']),
        ]);
        $user = new User(['model_provider' => 'openai', 'model_name' => 'gpt-4o-mini', 'model_api_key' => 'sk-test-key']);

        [$result, $entries] = Context::scope(function () use ($user): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser($user);
            $ok = $model->toolTurn('Repair', '{}', [], [], microtime(true) + 120, static fn () => null);

            return [$ok, app(RunActivityFeed::class)->entries()];
        }, hidden: ['qa_run_id' => 778, 'qa_tool_stage' => 'repair_tool_turn', 'qa_model_attempts' => []]);

        $this->assertSame('search_source', $result['calls'][0]['name']);
        $this->assertCount(2, $entries);
        $this->assertSame('done', $entries[0]['status']);
        $this->assertSame('Provider busy (503) — retrying in 3s', $entries[0]['detail']);

        $client = (new ModelClient)->forUser($user);
        try {
            $client->toolTurn('Repair', '{}', [], [], microtime(true) + 120, static fn () => null);
            $this->fail('Expected 503 when Retry-After exceeds cap.');
        } catch (RuntimeException $exception) {
            $this->assertSame(503, $exception->getCode());
            $this->assertSame('unavailable', $client->toolFailure());
        }
    }

    public function test_primary_hydrogen_retries_transient_503_calmly_before_switching_to_flash(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['error' => ['status' => 503, 'issue' => 'unavailable']])
                ->push([
                    'assistant' => '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}',
                    'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]],
                ]),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $result = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 120, static fn () => null);

        $this->assertSame('inspect_page', $result['calls'][0]['name']);
        $recorded = Http::recorded()->map(fn (array $pair): array => [
            'model' => $pair[0]['model'],
            'key' => $pair[0]['api_key'],
            'thinking' => $pair[0]['thinking'],
            'max_output_tokens' => $pair[0]['max_output_tokens'],
            'max_thinking_seconds' => $pair[0]['max_thinking_seconds'],
            'max_thought_chars' => $pair[0]['max_thought_chars'],
        ])->all();
        $this->assertSame([
            ['model' => 'gemini-4-hydrogen', 'key' => 'slot-key-1', 'thinking' => ['thinkingLevel' => 'MEDIUM'], 'max_output_tokens' => 16_384, 'max_thinking_seconds' => 75, 'max_thought_chars' => 16_000],
            ['model' => 'gemini-4-hydrogen', 'key' => 'slot-key-1', 'thinking' => ['thinkingLevel' => 'MEDIUM'], 'max_output_tokens' => 16_384, 'max_thinking_seconds' => 75, 'max_thought_chars' => 16_000],
        ], $recorded);
    }

    public function test_gemma_models_use_high_rpm_pacing_by_default(): void
    {
        config(['autoqa.gemini_tool_pace_ms' => 12_000, 'autoqa.gemini_rpm_limits' => []]);
        $state = app(GeminiPoolState::class);

        $this->assertSame(['pace_ms' => 12_000, 'max_per_minute' => 5], $state->paceConfigFor('gemini-4-hydrogen'));
        $this->assertSame(['pace_ms' => 2_000, 'max_per_minute' => 30], $state->paceConfigFor('gemma-4-31b-it'));
    }

    public function test_new_tool_sessions_cycle_keys_round_robin_while_pinned_turns_stay_on_assigned_slot(): void
    {
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2', 'slot-key-3'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}},"thoughtSignature":"c2lnbmVk"}]}';
        Http::fake([
            $gateway => Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]),
        ]);

        $deadline = microtime(true) + 60;
        $tools = GuidedBrowserReview::tools();

        // Session 1 (Browser Review): starts on K1 and stays pinned to K1 across turns.
        $runOne = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $turn1 = $runOne->toolTurn('Review', '{}', [], $tools, $deadline, static fn () => null);
        $history1 = [['assistant' => $turn1['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]];
        $turn2 = $runOne->toolTurn('Review', '{}', $history1, $tools, $deadline, static fn () => null);
        $history1[] = ['assistant' => $turn2['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]];
        $runOne->toolTurn('Review', '{}', $history1, $tools, $deadline, static fn () => null);

        // Session 2 (Native Repair on same run): fresh history starts on K2 and stays pinned to K2.
        $repairTurn1 = $runOne->toolTurn('Repair', '{}', [], $tools, $deadline, static fn () => null);
        $repairHistory = [['assistant' => $repairTurn1['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]];
        $runOne->toolTurn('Repair', '{}', $repairHistory, $tools, $deadline, static fn () => null);

        // Session 3 (Next run, separate ModelClient instance): starts on K3.
        $runTwo = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $runTwo->toolTurn('Review', '{}', [], $tools, $deadline, static fn () => null);

        // Session 4 (Subsequent run): wraps back to K1.
        $runThree = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $runThree->toolTurn('Review', '{}', [], $tools, $deadline, static fn () => null);

        $recorded = Http::recorded()->map(fn (array $pair): array => [$pair[0]['model'], $pair[0]['api_key']])->all();
        $this->assertSame([
            ['gemini-4-hydrogen', 'slot-key-1'],
            ['gemini-4-hydrogen', 'slot-key-1'],
            ['gemini-4-hydrogen', 'slot-key-1'],
            ['gemini-4-hydrogen', 'slot-key-2'],
            ['gemini-4-hydrogen', 'slot-key-2'],
            ['gemini-4-hydrogen', 'slot-key-3'],
            ['gemini-4-hydrogen', 'slot-key-1'],
        ], $recorded);
    }

    public function test_pinned_tool_turn_fails_over_immediately_on_daily_quota_to_same_model_next_key_before_stepping_down(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 11, 0, 0, 'America/Los_Angeles'));
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2', 'slot-key-3'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_model' => 'qwen3:14b',
            'autoqa.senopati_api_key' => 'synthetic-senopati-key',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $fallback = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 429, 'issue' => 'daily_quota', 'retry_after' => 30]])
                ->push(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => 429, 'issue' => 'daily_quota']])
                ->push(['error' => ['status' => 429, 'issue' => 'daily_quota']])
                ->push(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]),
            $fallback => Http::response(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [[
                'id' => 'senopati-1', 'type' => 'function', 'function' => ['name' => 'finish_qa', 'arguments' => '{"summary":"Fallback"}'],
            ]]]]]]),
        ]);

        [$entries, $recorded] = Context::scope(function (): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $deadline = microtime(true) + 120;
            $tools = GuidedBrowserReview::tools();

            // Starts pinned on (gemini-4-hydrogen, slot-key-1).
            $first = $model->toolTurn('Inspect', '{}', [], $tools, $deadline, static fn () => null);

            // Turn 2 hits daily_quota -> never retries, unpins via switchToolFallback().
            try {
                $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], $tools, $deadline, static fn () => null);
                $this->fail('Expected daily quota error.');
            } catch (RuntimeException) {
                $this->assertSame('daily_quota', $model->toolFailure());
                $this->assertTrue($model->switchToolFallback());
            }

            // Fresh fallback session stays on best model (gemini-4-hydrogen) using next key (slot-key-2).
            $second = $model->toolTurn('Inspect', '{}', [], $tools, $deadline, static fn () => null);
            $entriesAfterKeySwitch = app(RunActivityFeed::class)->entries();

            // Now slot-key-2 hits daily_quota -> fallback tries slot-key-3 (also daily_quota) -> steps down to gemini-3.8-flash!
            try {
                $model->toolTurn('Inspect', '{}', [['assistant' => $second['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], $tools, $deadline, static fn () => null);
                $this->fail('Expected daily quota error on K2.');
            } catch (RuntimeException) {
                $this->assertTrue($model->switchToolFallback());
            }
            $model->toolTurn('Inspect', '{}', [], $tools, $deadline, static fn () => null);

            $recorded = Http::recorded()->map(fn (array $pair): array => [$pair[0]['model'], $pair[0]['api_key']])->all();

            return [$entriesAfterKeySwitch, $recorded];
        }, hidden: ['qa_run_id' => 888, 'qa_tool_stage' => 'browser_tool_turn', 'qa_model_attempts' => []]);

        Sleep::assertNeverSlept();
        $this->assertSame('Daily limit reached — switching key', $entries[1]['detail']);
        $this->assertSame([
            ['gemini-4-hydrogen', 'slot-key-1'],
            ['gemini-4-hydrogen', 'slot-key-1'],
            ['gemini-4-hydrogen', 'slot-key-2'],
            ['gemini-4-hydrogen', 'slot-key-2'],
            ['gemini-4-hydrogen', 'slot-key-3'],
            ['gemini-3.8-flash', 'slot-key-1'],
        ], $recorded);

        // Persists across separate ModelClient instances 2 hours later (not clamped to 3600s).
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 13, 0, 0, 'America/Los_Angeles'));
        $state = app(GeminiPoolState::class);
        foreach (['slot-key-1', 'slot-key-2', 'slot-key-3'] as $key) {
            $this->assertTrue($state->isSlotDailyExhausted('gemini-4-hydrogen', $state->keyFingerprint($key)));
        }
    }

    public function test_pinned_tool_turn_stops_before_firing_when_proactive_rpd_limit_is_reached(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 15, 0, 0, 'America/Los_Angeles'));
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_rpd_limits' => ['gemini-4-hydrogen' => 2],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]),
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 60;
        $tools = GuidedBrowserReview::tools();

        $t1 = $model->toolTurn('Inspect', '{}', [], $tools, $deadline, static fn () => null);
        $history = [['assistant' => $t1['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]];
        $t2 = $model->toolTurn('Inspect', '{}', $history, $tools, $deadline, static fn () => null);
        $history[] = ['assistant' => $t2['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]];

        // Turn 3 must NOT fire a doomed 3rd request on slot-key-1; it fails cleanly and switches to slot-key-2.
        try {
            $model->toolTurn('Inspect', '{}', $history, $tools, $deadline, static fn () => null);
            $this->fail('Expected proactive daily limit exception.');
        } catch (RuntimeException) {
            $this->assertSame('daily_quota', $model->toolFailure());
            $this->assertTrue($model->switchToolFallback());
        }

        $model->toolTurn('Inspect', '{}', [], $tools, $deadline, static fn () => null);

        $recordedKeys = Http::recorded()->map(fn (array $pair): string => $pair[0]['api_key'])->all();
        $this->assertSame(['slot-key-1', 'slot-key-1', 'slot-key-2'], $recordedKeys);
    }

    public function test_new_tool_session_prefers_immediately_ready_key_on_best_model_over_pacing_wait(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 12_000,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]),
        ]);

        // Put slot-key-1 inside its pacing window while cursor points back to slot 0.
        $state = app(GeminiPoolState::class);
        $now = $state->clock();
        $state->recordSlotTiming('gemini-4-hydrogen', $state->keyFingerprint('slot-key-1'), $now, $now);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 60, static fn () => null);

        Sleep::assertNeverSlept();
        $recorded = Http::recorded()->map(fn (array $pair): array => [$pair[0]['model'], $pair[0]['api_key']])->all();
        $this->assertSame([['gemini-4-hydrogen', 'slot-key-2']], $recorded);
    }

    public function test_primary_503_caps_retries_and_gemma_compacts_large_initial_context_while_gemini_stays_full(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemma-4-31b-it'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2', 'slot-key-3'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => function (Request $request) use ($signed) {
                if ($request['model'] === 'gemini-4-hydrogen') {
                    return Http::response(['error' => ['status' => 503, 'issue' => 'unavailable']]);
                }

                return Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]);
            },
        ]);

        $hugeInitial = json_encode([
            'goal' => 'Inspect dashboard',
            'preloaded_files' => [
                'app/A.php' => ['content' => str_repeat('a', 15_000)],
                'app/B.php' => ['content' => str_repeat('b', 15_000)],
                'app/C.php' => ['content' => str_repeat('c', 15_000)],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $result = $model->toolTurn('Inspect', $hugeInitial, [], GuidedBrowserReview::tools(), microtime(true) + 120, static fn () => null);
        $this->assertSame('inspect_page', $result['calls'][0]['name']);

        $recorded = Http::recorded()->map(fn (array $pair): array => [
            'model' => $pair[0]['model'],
            'initial_len' => strlen((string) $pair[0]['initial']),
        ])->all();

        $hydrogenCalls = array_values(array_filter($recorded, static fn (array $r): bool => $r['model'] === 'gemini-4-hydrogen'));
        $gemmaCalls = array_values(array_filter($recorded, static fn (array $r): bool => $r['model'] === 'gemma-4-31b-it'));

        // Primary 503 should make at most 3 attempts (1 + 1 retry on key 1 + 1 check on key 2), NOT 9!
        $this->assertCount(3, $hydrogenCalls);
        // Gemini receives full untruncated initial payload.
        $this->assertSame(strlen($hugeInitial), $hydrogenCalls[0]['initial_len']);
        // Gemma receives compacted initial payload under its free-tier TPM budget.
        $this->assertCount(1, $gemmaCalls);
        $this->assertLessThan(20_000, $gemmaCalls[0]['initial_len']);
    }

    public function test_thinking_loop_retries_once_concisely_then_rotates_without_global_model_cooldown(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['error' => ['status' => null, 'issue' => 'thinking_loop'], 'thoughts' => 'Looping first attempt'])
                ->push(['error' => ['status' => null, 'issue' => 'thinking_loop'], 'thoughts' => 'Looping concise retry'])
                ->push(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]),
        ]);

        [$result, $entries] = Context::scope(function (): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $res = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 120, static fn () => null);

            return [$res, app(RunActivityFeed::class)->entries()];
        }, hidden: ['qa_run_id' => 901, 'qa_tool_stage' => 'browser_tool_turn', 'qa_model_attempts' => []]);

        $this->assertSame('inspect_page', $result['calls'][0]['name']);
        $this->assertFalse(app(GeminiPoolState::class)->isModelCooledDown('gemini-4-hydrogen'));
        $recorded = Http::recorded()->map(fn (array $pair): array => [
            'model' => $pair[0]['model'],
            'thinking' => $pair[0]['thinking'],
            'concise_hint' => str_contains((string) $pair[0]['system'], 'Keep reasoning under 4 sentences'),
            'max_thinking_seconds' => $pair[0]['max_thinking_seconds'],
            'max_thought_chars' => $pair[0]['max_thought_chars'],
        ])->all();
        $this->assertSame([
            ['model' => 'gemini-4-hydrogen', 'thinking' => ['thinkingLevel' => 'MEDIUM'], 'concise_hint' => false, 'max_thinking_seconds' => 75, 'max_thought_chars' => 16_000],
            ['model' => 'gemini-4-hydrogen', 'thinking' => ['thinkingLevel' => 'LOW'], 'concise_hint' => true, 'max_thinking_seconds' => 45, 'max_thought_chars' => 6_000],
            ['model' => 'gemini-3.8-flash', 'thinking' => ['thinkingLevel' => 'MEDIUM'], 'concise_hint' => false, 'max_thinking_seconds' => 75, 'max_thought_chars' => 16_000],
        ], $recorded);
        $this->assertSame('Thinking loop stopped — retrying concisely', $entries[0]['detail']);
        $this->assertSame('Thinking loop stopped — switching model', $entries[1]['detail']);
        $this->assertSame('done', $entries[2]['status']);
    }

    public function test_pinned_thinking_timeout_retries_concisely_then_rotates_on_fallback_without_global_cooldown(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => Http::sequence()
                ->push(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]])
                ->push(['error' => ['status' => null, 'issue' => 'thinking_timeout'], 'thoughts' => 'Too long'])
                ->push(['error' => ['status' => null, 'issue' => 'thinking_timeout'], 'thoughts' => 'Still too long'])
                ->push(['assistant' => $signed, 'calls' => [['name' => 'finish_qa', 'id' => null, 'arguments' => ['summary' => 'Done']]]]),
        ]);

        [$rotated, $entries] = Context::scope(function (): array {
            app(RunActivityFeed::class)->reset();
            $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
            $deadline = microtime(true) + 120;
            $first = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);

            try {
                $model->toolTurn('Inspect', '{}', [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
                $this->fail('Expected thinking_timeout exception after concise retry.');
            } catch (RuntimeException) {
                $this->assertSame('thinking_timeout', $model->toolFailure());
                $this->assertTrue($model->switchToolFallback());
            }

            $next = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);

            return [$next, app(RunActivityFeed::class)->entries()];
        }, hidden: ['qa_run_id' => 902, 'qa_tool_stage' => 'browser_tool_turn', 'qa_model_attempts' => []]);

        $this->assertSame('finish_qa', $rotated['calls'][0]['name']);
        $this->assertFalse(app(GeminiPoolState::class)->isModelCooledDown('gemini-4-hydrogen'));
        $this->assertSame('Thinking limit reached — retrying concisely', $entries[1]['detail']);
        $this->assertSame('Thinking limit reached — switching model', $entries[2]['detail']);
        $recordedModels = Http::recorded()->map(fn (array $pair): array => [$pair[0]['model'], $pair[0]['thinking']])->all();
        $this->assertSame([
            ['gemini-4-hydrogen', ['thinkingLevel' => 'MEDIUM']],
            ['gemini-4-hydrogen', ['thinkingLevel' => 'MEDIUM']],
            ['gemini-4-hydrogen', ['thinkingLevel' => 'LOW']],
            ['gemini-3.8-flash', ['thinkingLevel' => 'MEDIUM']],
        ], $recordedModels);
    }

    public function test_fresh_slow_503_stall_over_thirty_seconds_rotates_immediately_without_retrying_same_slot(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            $gateway => function (Request $request) use ($signed) {
                if ($request['model'] === 'gemini-4-hydrogen') {
                    $this->travel(35)->seconds();

                    return Http::response(['error' => ['status' => 503, 'issue' => 'unavailable']]);
                }

                return Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]);
            },
        ]);

        $model = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $result = $model->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 300, static fn () => null);
        $this->assertSame('inspect_page', $result['calls'][0]['name']);
        $recorded = Http::recorded()->map(fn (array $pair): string => $pair[0]['model'])->all();
        $this->assertSame(['gemini-4-hydrogen', 'gemini-3.8-flash'], $recorded);
    }

    public function test_pinned_slow_503_stall_over_thirty_seconds_rotates_immediately_without_retrying_same_slot(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_models' => ['gemini-4-hydrogen', 'gemini-3.8-flash'],
            'autoqa.gemini_api_keys' => ['slot-key-1', 'slot-key-2'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
            'autoqa.browser_worker_url' => 'http://127.0.0.1:8811',
            'autoqa.browser_worker_token' => str_repeat('a', 32),
        ]);
        $gateway = 'http://127.0.0.1:8811/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        $pinnedCalls = 0;
        Http::fake([
            $gateway => function (Request $request) use (&$pinnedCalls, $signed) {
                $pinnedCalls++;
                if ($pinnedCalls === 1) {
                    return Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]);
                }
                if ($request['model'] === 'gemini-4-hydrogen') {
                    $this->travel(35)->seconds();

                    return Http::response(['error' => ['status' => 503, 'issue' => 'unavailable']]);
                }

                return Http::response(['assistant' => $signed, 'calls' => [['name' => 'finish_qa', 'id' => null, 'arguments' => ['summary' => 'Done']]]]);
            },
        ]);

        $pinnedClient = (new ModelClient)->forUser(new User(['model_provider' => 'server_gemini']));
        $deadline = microtime(true) + 300;
        $firstTurn = $pinnedClient->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        try {
            $pinnedClient->toolTurn('Inspect', '{}', [['assistant' => $firstTurn['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['ok' => true]]]]], GuidedBrowserReview::tools(), $deadline, static fn () => null);
            $this->fail('Expected slow 503 on pinned slot to rotate immediately.');
        } catch (RuntimeException) {
            $this->assertSame('unavailable', $pinnedClient->toolFailure());
            $this->assertTrue($pinnedClient->switchToolFallback());
        }

        $afterRotate = $pinnedClient->toolTurn('Inspect', '{}', [], GuidedBrowserReview::tools(), $deadline, static fn () => null);
        $this->assertSame('finish_qa', $afterRotate['calls'][0]['name']);
        $pinnedRecorded = Http::recorded()->map(fn (array $pair): string => $pair[0]['model'])->all();
        $this->assertSame(['gemini-4-hydrogen', 'gemini-4-hydrogen', 'gemini-3.8-flash'], $pinnedRecorded);
    }

    private function localClient(): ModelClient
    {
        return (new ModelClient)->forUser(new User(['model_provider' => 'local']));
    }
}
