<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GeminiModelPool;
use App\Services\GeminiPoolState;
use App\Services\GuidedBrowserReview;
use App\Services\ModelClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class ServerGeminiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const GOOGLE_MODELS = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const PREFERRED = self::GOOGLE_MODELS.'gemini-preferred-model:generateContent';

    private const FALLBACK = self::GOOGLE_MODELS.'gemini-fallback-model:generateContent';

    private const GEMMA_31B = self::GOOGLE_MODELS.'gemma-4-31b-it:generateContent';

    private const GEMMA_26B = self::GOOGLE_MODELS.'gemma-4-26b-a4b-it:generateContent';

    private const SENOPATI = 'https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions';

    private const SENOPATI_KEY = 'senopati-fallback-key';

    private const KEYS = ['first-server-key', 'second-server-key', 'third-server-key'];

    private const DECISION = ['tool' => 'assert_text', 'text' => 'Account dashboard'];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('autoqa.gemini_api_keys', self::KEYS);
        config()->set('autoqa.gemini_models', ['gemini-preferred-model', 'gemini-fallback-model']);
        config()->set('autoqa.gemini_tool_pace_ms', 0);
        config()->set('autoqa.gemini_rpd_limits', []);
        config()->set('autoqa.gemini_rpm_limits', []);
        config()->set('autoqa.senopati_api_key', null);
        Http::preventStrayRequests();
    }

    public function test_native_google_turns_rotate_limited_keys_then_pin_the_signed_session(): void
    {
        $endpoint = 'http://127.0.0.1:3001/internal/gemini-turn';
        config(['autoqa.browser_worker_token' => 'fixture-worker-token-32-characters', 'autoqa.gemini_tool_pace_ms' => 0]);
        $signedContent = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}},"thoughtSignature":"c2lnbmVk"}]}';
        $call = ['name' => 'inspect_page', 'id' => null, 'arguments' => []];
        Http::fake([$endpoint => Http::sequence()
            ->push(['error' => ['status' => 429, 'issue' => 'rate_limit']])
            ->push(['assistant' => $signedContent, 'calls' => [$call]])
            ->push(['assistant' => $signedContent, 'calls' => [$call]])]);
        $model = $this->serverGemini();
        $tools = GuidedBrowserReview::tools();
        $first = $model->toolTurn('Review the fixture', '{}', [], $tools, microtime(true) + 10, fn () => null);
        $history = [['assistant' => $first['assistant'], 'results' => [['name' => 'inspect_page', 'output' => ['title' => 'Fixture']]]]];

        $model->toolTurn('Review the fixture', '{}', $history, $tools, microtime(true) + 10, fn () => null);

        $requests = Http::recorded()->map(fn (array $record): array => $record[0]->data())->all();
        $this->assertSame([self::KEYS[0], self::KEYS[1], self::KEYS[1]], array_column($requests, 'api_key'));
        $this->assertSame($signedContent, $requests[2]['history'][0]['assistant']);
        $this->assertSame(['inspect_page', 'inspect_page'], [$first['calls'][0]['name'], $requests[2]['history'][0]['results'][0]['name']]);
    }

    public function test_native_google_invalid_request_is_not_retried(): void
    {
        config(['autoqa.browser_worker_token' => 'fixture-worker-token-32-characters', 'autoqa.gemini_tool_pace_ms' => 0]);
        Http::fake(['http://127.0.0.1:3001/internal/gemini-turn' => Http::response(['error' => ['status' => 400, 'issue' => 'invalid_request']])]);

        try {
            $this->serverGemini()->toolTurn('Review the fixture', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 10, fn () => null);
            $this->fail('Expected the native request to stop.');
        } catch (RuntimeException $exception) {
            $this->assertSame(400, $exception->getCode());
        }
        Http::assertSentCount(1);
    }

    public function test_tries_every_key_before_moving_down_the_model_list_and_stops_on_success(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['tool' => ['type' => 'string', 'enum' => ['assert_text']], 'text' => ['type' => 'string']],
            'required' => ['tool', 'text'],
        ];
        Http::fake([
            self::PREFERRED => Http::sequence()->pushStatus(429)->pushStatus(429)->pushStatus(429),
            self::FALLBACK => Http::sequence()->pushStatus(429)->push($this->geminiDecision()),
        ]);

        $result = $this->serverGemini()->decide('Check registration.', ['page' => 'Registration form'], schema: $schema);

        $this->assertSame(self::DECISION, $result);
        $this->assertSame([
            [self::PREFERRED, 'first-server-key'],
            [self::PREFERRED, 'second-server-key'],
            [self::PREFERRED, 'third-server-key'],
            [self::FALLBACK, 'first-server-key'],
            [self::FALLBACK, 'second-server-key'],
        ], $this->recordedAttempts());
        foreach (Http::recorded() as [$request]) {
            $data = $request->data();
            $this->assertSame('application/json', $data['generationConfig']['responseMimeType']);
            $this->assertSame($schema, $data['generationConfig']['responseJsonSchema']);
            $this->assertArrayNotHasKey('tools', $data);
            foreach (self::KEYS as $key) {
                $this->assertStringNotContainsString($key, $request->body());
            }
        }
    }

    public function test_a_limited_pair_cools_down_across_decisions_and_runs_until_cooldown_expires(): void
    {
        $this->freezeTime();
        Http::fake([
            self::PREFERRED => Http::sequence()
                ->push(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '120'])
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($this->geminiDecision()),
        ]);
        $client = $this->serverGemini();

        $client->decide('Inspect.', []);
        $client->decide('Continue.', []);
        $this->serverGemini()->decide('New run skips cooled key.', []);
        $this->travel(120)->seconds();
        $client->decide('Next round-robin slot after cooldown.', []);
        $client->decide('Recovered slot.', []);

        $this->assertSame([
            [self::PREFERRED, 'first-server-key'],
            [self::PREFERRED, 'second-server-key'],
            [self::PREFERRED, 'third-server-key'],
            [self::PREFERRED, 'second-server-key'],
            [self::PREFERRED, 'third-server-key'],
            [self::PREFERRED, 'first-server-key'],
        ], $this->recordedAttempts());
    }

    public function test_a_short_503_is_retried_on_the_same_model_and_key_before_fallback(): void
    {
        Sleep::fake();
        Http::fake([
            self::PREFERRED => Http::sequence()->pushStatus(503)->push($this->geminiDecision()),
        ]);

        $decision = $this->serverGemini()->decide('Check.', []);

        $this->assertSame(self::DECISION, $decision);
        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[0]],
        ], $this->recordedAttempts());
        Sleep::assertSequence([Sleep::for(1)->second()]);
    }

    public function test_a_second_503_cools_down_the_model_and_cycles_keys_on_the_next_model(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::fake([
            self::PREFERRED => Http::sequence()->pushStatus(503)->pushStatus(503),
            self::FALLBACK => Http::sequence()->push($this->geminiDecision())->push($this->geminiDecision()),
        ]);
        $client = $this->serverGemini();

        $decision = $client->decide('Check.', []);
        $client->decide('Continue during the cooldown.', []);

        $this->assertSame(self::DECISION, $decision);
        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[0]],
            [self::FALLBACK, self::KEYS[1]],
            [self::FALLBACK, self::KEYS[2]],
        ], $this->recordedAttempts());
        Sleep::assertSleptTimes(1);
    }

    public function test_a_503_with_a_long_retry_after_skips_the_model_until_the_cooldown_ends(): void
    {
        $this->freezeTime();
        Sleep::fake();
        Http::fake([
            self::PREFERRED => Http::sequence()
                ->push($this->geminiDecision())
                ->push(['error' => ['status' => 'UNAVAILABLE']], 503, ['Retry-After' => '120'])
                ->push($this->geminiDecision()),
            self::FALLBACK => Http::sequence()->push($this->geminiDecision())->push($this->geminiDecision()),
        ]);
        $client = $this->serverGemini();

        $client->decide('Inspect.', []);
        $fallbackDecision = $client->decide('Continue.', []);
        $this->travel(119)->seconds();
        $client->decide('Still cooling down.', []);
        $this->travel(1)->seconds();
        $client->decide('After the cooldown.', []);

        $this->assertSame(self::DECISION, $fallbackDecision);
        $this->assertSame([
            [self::PREFERRED, 'first-server-key'],
            [self::PREFERRED, 'second-server-key'],
            [self::FALLBACK, 'third-server-key'],
            [self::FALLBACK, 'first-server-key'],
            [self::PREFERRED, 'second-server-key'],
        ], $this->recordedAttempts());
        Sleep::assertNeverSlept();
    }

    public function test_tries_both_gemma_models_before_senopati_and_keeps_provider_credentials_separate(): void
    {
        config()->set('autoqa.gemini_models', ['gemini-preferred-model', 'gemma-4-31b-it', 'gemma-4-26b-a4b-it']);
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        config()->set('autoqa.senopati_model', 'qwen3:14b');
        Http::fake([
            self::PREFERRED => Http::response([], 429),
            self::GEMMA_31B => Http::response([], 429),
            self::GEMMA_26B => Http::response([], 429),
            self::SENOPATI => Http::response($this->senopatiDecision()),
        ]);

        $decision = $this->serverGemini()->decide('Check registration.', ['page' => 'Registration form']);

        $this->assertSame(self::DECISION, $decision);
        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
            [self::GEMMA_31B, self::KEYS[0]],
            [self::GEMMA_31B, self::KEYS[1]],
            [self::GEMMA_31B, self::KEYS[2]],
            [self::GEMMA_26B, self::KEYS[0]],
            [self::GEMMA_26B, self::KEYS[1]],
            [self::GEMMA_26B, self::KEYS[2]],
            [self::SENOPATI, null],
        ], $this->recordedAttempts());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SENOPATI
            && $request->hasHeader('Authorization', 'Bearer '.self::SENOPATI_KEY)
            && $request['model'] === 'qwen3:14b'
            && $request['messages'][1]['role'] === 'user'
            && str_contains($request['messages'][1]['content'], 'Registration form'));
        Http::assertNotSent(fn (Request $request): bool => $request->url() !== self::SENOPATI && $request->hasHeader('Authorization'));
        foreach (Http::recorded() as [$request]) {
            foreach ([...self::KEYS, self::SENOPATI_KEY] as $key) {
                $this->assertStringNotContainsString($key, $request->body());
            }
        }
    }

    public function test_a_successful_gemma_response_stops_fallback_and_uses_the_google_schema(): void
    {
        config()->set('autoqa.gemini_models', ['gemma-4-31b-it', 'gemma-4-26b-a4b-it']);
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        $schema = [
            'type' => 'object',
            'properties' => ['tool' => ['type' => 'string'], 'text' => ['type' => 'string']],
            'required' => ['tool', 'text'],
        ];
        Http::fake([
            self::GEMMA_31B => Http::response($this->geminiDecision()),
        ]);

        $decision = $this->serverGemini()->decide('Check registration.', [], schema: $schema);

        $this->assertSame(self::DECISION, $decision);
        $this->assertSame([[self::GEMMA_31B, self::KEYS[0]]], $this->recordedAttempts());
        Http::assertSent(fn (Request $request): bool => $request['generationConfig']['responseJsonSchema'] === $schema);
    }

    public function test_managed_connection_checks_models_on_the_senopati_gateway_when_only_its_key_is_configured(): void
    {
        config()->set('autoqa.gemini_api_keys', []);
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        $modelsUrl = 'https://senopati.lab-alpro.com/llm-gateway/v1/models';
        Http::fake([$modelsUrl => Http::response(['data' => [['id' => 'qwen3:14b']]])]);

        $health = $this->serverGemini()->health();

        $this->assertTrue($health['ready']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $modelsUrl
            && $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer '.self::SENOPATI_KEY));
    }

    public function test_a_missing_model_skips_only_the_pair_but_a_denied_key_is_skipped_on_lower_models(): void
    {
        Http::fake([
            self::PREFERRED => Http::sequence()->pushStatus(404)
                ->push(['error' => ['details' => [['reason' => 'API_KEY_SERVICE_BLOCKED']]]], 403)
                ->pushStatus(429),
            self::FALLBACK => Http::sequence()->pushStatus(429)->push($this->geminiDecision()),
        ]);

        $result = $this->serverGemini()->decide('Check.', []);

        $this->assertSame(self::DECISION, $result);
        $this->assertSame([
            [self::PREFERRED, 'first-server-key'],
            [self::PREFERRED, 'second-server-key'],
            [self::PREFERRED, 'third-server-key'],
            [self::FALLBACK, 'first-server-key'],
            [self::FALLBACK, 'third-server-key'],
        ], $this->recordedAttempts());
    }

    public function test_an_exhausted_pool_reports_that_no_configured_model_can_run(): void
    {
        $limited = ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota for first-server-key exhausted.']];
        Http::fake([
            self::PREFERRED => Http::response($limited, 429),
            self::FALLBACK => Http::response($limited, 429),
        ]);

        try {
            $this->serverGemini()->decide('Check.', []);
            $this->fail('Expected the exhausted pool to stop.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('model-settings.gemini_exhausted'), $exception->getMessage());
        }

        Http::assertSentCount(6);
    }

    public function test_a_connection_failure_and_truncated_http_200_response_leave_time_for_a_valid_fallback(): void
    {
        config(['autoqa.senopati_api_key' => self::SENOPATI_KEY, 'autoqa.senopati_model' => 'qwen3:14b']);
        Http::fake([
            self::PREFERRED => Http::failedConnection(),
            self::FALLBACK => Http::response(['candidates' => [['finishReason' => 'MAX_TOKENS']], 'responseId' => 'truncated-example']),
            self::SENOPATI => Http::response($this->senopatiDecision()),
        ]);

        [$decision, $trace] = Context::scope(function (): array {
            $decision = $this->serverGemini()->decide('Repair the date sort.', [], 20);

            return [$decision, Context::getHidden('qa_model_attempts')];
        }, hidden: ['qa_run_id' => 123, 'qa_model_attempts' => []]);

        $this->assertSame(self::DECISION, $decision);
        $this->assertSame(['connection_failed', 'output_token_limit', 'completed'], array_column($trace, 'outcome'));
        $this->assertSame('truncated-example', $trace[1]['response_id']);
        $this->assertStringNotContainsString(self::SENOPATI_KEY, json_encode($trace, JSON_THROW_ON_ERROR));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SENOPATI);
    }

    public function test_an_invalid_request_stops_without_exposing_the_provider_error_or_trying_other_keys(): void
    {
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        Http::fake([
            self::PREFERRED => Http::response(['error' => [
                'status' => 'INVALID_ARGUMENT',
                'message' => 'Request with first-server-key was invalid.',
            ]], 400),
            self::SENOPATI => Http::response($this->senopatiDecision()),
        ]);

        try {
            $this->serverGemini()->decide('Check.', []);
            $this->fail('Expected the invalid request to stop.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('first-server-key', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame([[self::PREFERRED, 'first-server-key']], $this->recordedAttempts());
    }

    public function test_a_rejected_response_schema_is_logged_and_retried_on_the_same_model_and_key(): void
    {
        $schema = ['type' => 'object', 'required' => ['tool']];
        Http::fake([self::PREFERRED => Http::sequence()
            ->push(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'Unsupported responseJsonSchema involving first-server-key.']], 400)
            ->push([...$this->geminiDecision(), 'usageMetadata' => ['promptTokenCount' => 1800]])]);

        [$result, $trace] = Context::scope(function () use ($schema): array {
            $decision = $this->serverGemini()->decide('Check the dashboard.', [], schema: $schema);

            return [$decision, Context::getHidden('qa_model_attempts')];
        }, hidden: ['qa_run_id' => 123, 'qa_model_attempts' => []]);

        $this->assertSame(self::DECISION, $result);
        $this->assertSame([[self::PREFERRED, self::KEYS[0]], [self::PREFERRED, self::KEYS[0]]], $this->recordedAttempts());
        $retry = Http::recorded()->last()[0];
        $this->assertArrayNotHasKey('responseJsonSchema', $retry['generationConfig']);
        $this->assertSame('application/json', $retry['generationConfig']['responseMimeType']);
        $this->assertStringContainsString(json_encode($schema, JSON_THROW_ON_ERROR), $retry['systemInstruction']['parts'][1]['text']);
        $this->assertSame('response_schema', $trace[0]['request_issue']);
        $this->assertSame(1800, $trace[1]['input_tokens']);
        $this->assertStringNotContainsString(self::KEYS[0], json_encode($trace, JSON_THROW_ON_ERROR));
    }

    public function test_a_response_echoing_any_pooled_key_is_refused_without_fallback(): void
    {
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        Http::fake([
            self::PREFERRED => Http::response($this->geminiDecision(['tool' => 'fill', 'value' => 'second-server-key'])),
            self::SENOPATI => Http::response($this->senopatiDecision()),
        ]);

        try {
            $this->serverGemini()->decide('Check.', []);
            $this->fail('Expected credential-like output to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('second-server-key', $exception->getMessage());
        }

        $this->assertSame([[self::PREFERRED, 'first-server-key']], $this->recordedAttempts());
    }

    public function test_pooled_server_gemini_can_be_saved_without_a_personal_key_or_model(): void
    {
        $user = User::factory()->create([
            'model_provider' => 'gemini', 'model_name' => 'personal-model', 'model_api_key' => 'personal-key',
        ]);

        $this->actingAs($user)->post(route('settings.model'), ['model_provider' => 'server_gemini'])
            ->assertRedirect(route('dashboard', ['panel' => 'settings']))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id, 'model_provider' => 'server_gemini', 'model_name' => null, 'model_api_key' => null,
        ]);
        $this->assertTrue(app(ModelClient::class)->forUser($user->fresh())->ready());
        Http::assertNothingSent();
    }

    public function test_personal_gemini_never_spends_the_server_pool_on_its_own_rate_limit(): void
    {
        $user = User::factory()->make([
            'model_provider' => 'gemini', 'model_name' => 'personal-model', 'model_api_key' => 'personal-key',
        ]);
        $personal = self::GOOGLE_MODELS.'personal-model:generateContent';
        Http::fake([$personal => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429)]);

        try {
            app(ModelClient::class)->forUser($user)->decide('Check.', []);
            $this->fail('Expected the personal limit to stop.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('personal-key', $exception->getMessage());
        }

        $this->assertSame([[$personal, 'personal-key']], $this->recordedAttempts());
    }

    public function test_configured_gemini_base_url_and_proxy_are_validated_and_applied_only_to_google_requests(): void
    {
        config([
            'autoqa.gemini_base_url' => 'https://gateway.example.test/v1beta/google-ai-studio/',
            'autoqa.gemini_proxy_url' => 'http://egress:proxy-pass-99@proxy.example.test:3128',
        ]);
        $this->assertSame('https://gateway.example.test/v1beta/google-ai-studio', GeminiModelPool::baseUrl());
        $this->assertSame('http://egress:proxy-pass-99@proxy.example.test:3128', GeminiModelPool::proxyUrl());
        $this->assertTrue(app(GeminiModelPool::class)->containsCredential('leaked proxy-pass-99'));

        Http::fake([
            'https://gateway.example.test/v1beta/google-ai-studio/models/gemini-preferred-model:generateContent' => Http::response($this->geminiDecision()),
        ]);

        $result = $this->serverGemini()->decide('Check.', []);

        $this->assertSame(self::DECISION, $result);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://gateway.example.test/v1beta/google-ai-studio/models/'));

        config([
            'autoqa.gemini_base_url' => 'http://insecure.example.test',
            'autoqa.gemini_proxy_url' => 'ftp://invalid.example.test',
        ]);
        $this->assertSame(GeminiModelPool::BASE_URL, GeminiModelPool::baseUrl());
        $this->assertNull(GeminiModelPool::proxyUrl());
    }

    public function test_default_managed_model_hierarchy_matches_exact_seven_google_models_followed_by_senopati(): void
    {
        $expectedModels = [
            'gemini-4-hydrogen',
            'gemini-3.8-flash',
            'gemini-3.6-flash',
            'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite',
            'gemma-4-31b-it',
            'gemma-4-26b-a4b-it',
        ];
        $previousEnv = getenv('GEMINI_MODELS');
        putenv('GEMINI_MODELS');
        unset($_ENV['GEMINI_MODELS'], $_SERVER['GEMINI_MODELS']);
        try {
            $defaults = require config_path('autoqa.php');
        } finally {
            if ($previousEnv !== false) {
                putenv('GEMINI_MODELS='.$previousEnv);
                $_ENV['GEMINI_MODELS'] = $previousEnv;
                $_SERVER['GEMINI_MODELS'] = $previousEnv;
            }
        }

        $this->assertSame($expectedModels, $defaults['gemini_models']);
        $this->assertSame('qwen3:14b', $defaults['senopati_model']);

        config()->set('autoqa.gemini_models', $expectedModels);
        config()->set('autoqa.gemini_api_keys', ['only-managed-key']);
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        config()->set('autoqa.senopati_model', 'qwen3:14b');

        $fakes = [self::SENOPATI => Http::response($this->senopatiDecision())];
        foreach ($expectedModels as $model) {
            $fakes[self::GOOGLE_MODELS.$model.':generateContent'] = Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429);
        }
        Http::fake($fakes);

        $decision = $this->serverGemini()->decide('Walk hierarchy.', []);

        $this->assertSame(self::DECISION, $decision);
        $expectedOrder = array_map(
            static fn (string $model): array => [self::GOOGLE_MODELS.$model.':generateContent', 'only-managed-key'],
            $expectedModels,
        );
        $expectedOrder[] = [self::SENOPATI, null];
        $this->assertSame($expectedOrder, $this->recordedAttempts());
    }

    public function test_stateless_decisions_cycle_evenly_across_all_three_keys_on_best_model(): void
    {
        Http::fake([
            self::PREFERRED => Http::response($this->geminiDecision()),
        ]);

        $this->serverGemini()->decide('Call 1.', []);
        $this->serverGemini()->decide('Call 2.', []);
        $this->serverGemini()->decide('Call 3.', []);
        $this->serverGemini()->decide('Call 4.', []);

        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
            [self::PREFERRED, self::KEYS[0]],
        ], $this->recordedAttempts());
    }

    public function test_rpd_exhaustion_persists_until_midnight_pacific_across_runs_and_falls_back_model_first(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'America/Los_Angeles'));
        config()->set('autoqa.senopati_api_key', self::SENOPATI_KEY);
        config()->set('autoqa.senopati_model', 'qwen3:14b');

        $perDayError = [
            'error' => [
                'code' => 429,
                'status' => 'RESOURCE_EXHAUSTED',
                'message' => 'You exceeded your current quota for first-server-key.',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                        'violations' => [[
                            'quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier',
                            'quotaMetric' => 'generativelanguage.googleapis.com/generate_content_free_tier_requests',
                            'quotaValue' => '20',
                        ]],
                    ],
                    [
                        '@type' => 'type.googleapis.com/google.rpc.RetryInfo',
                        'retryDelay' => '30s',
                    ],
                ],
            ],
        ];
        $zeroQuotaError = [
            'error' => [
                'code' => 429,
                'status' => 'RESOURCE_EXHAUSTED',
                'message' => 'Free tier requests limit: 0 for second-server-key.',
                'details' => [[
                    '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                    'violations' => [[
                        'quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier',
                        'quotaValue' => '0',
                    ]],
                ]],
            ],
        ];

        Http::fake([
            self::PREFERRED => Http::sequence()
                ->push($perDayError, 429)
                ->push($zeroQuotaError, 429)
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($perDayError, 429)
                ->push($this->geminiDecision()),
            self::FALLBACK => Http::sequence()
                ->push($this->geminiDecision())
                ->push($perDayError, 429)
                ->push($perDayError, 429)
                ->push($perDayError, 429),
            self::SENOPATI => Http::response($this->senopatiDecision()),
        ]);

        // Call 1: K1 hits PerDay, K2 hits zero-quota, K3 succeeds on PREFERRED.
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('Call 1.', []));

        // Travel 2 hours (well beyond 60s and 3600s): K1 and K2 remain exhausted across new runs; K3 serves PREFERRED.
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, 'America/Los_Angeles'));
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('Call 2.', []));

        // Call 3: K3 also hits PerDay -> steps down to FALLBACK on K1!
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('Call 3.', []));

        // Call 4: all 3 keys on FALLBACK hit PerDay -> falls back to Senopati qwen3:14b.
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('Call 4.', []));

        // Ensure raw keys never appear in cache storage.
        $store = Cache::store()->getStore();
        $ref = new \ReflectionProperty($store, 'storage');
        $serializedCache = json_encode($ref->getValue($store), JSON_THROW_ON_ERROR);
        foreach (self::KEYS as $key) {
            $this->assertStringNotContainsString($key, $serializedCache);
        }

        // Travel past midnight America/Los_Angeles + 60s buffer -> PREFERRED K1 recovers!
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 0, 1, 5, 'America/Los_Angeles'));
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('After daily reset.', []));

        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
            [self::PREFERRED, self::KEYS[2]],
            [self::PREFERRED, self::KEYS[2]],
            [self::FALLBACK, self::KEYS[0]],
            [self::FALLBACK, self::KEYS[1]],
            [self::FALLBACK, self::KEYS[2]],
            [self::FALLBACK, self::KEYS[0]],
            [self::SENOPATI, null],
            [self::PREFERRED, self::KEYS[1]],
        ], $this->recordedAttempts());
    }

    public function test_proactive_daily_rpd_counter_routes_away_without_firing_doomed_requests(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 14, 0, 0, 'America/Los_Angeles'));
        config()->set('autoqa.gemini_rpd_limits', ['gemini-preferred-model' => 1]);
        Http::fake([
            self::PREFERRED => Http::response($this->geminiDecision()),
            self::FALLBACK => Http::response($this->geminiDecision()),
        ]);

        $this->serverGemini()->decide('Call 1.', []);
        $this->serverGemini()->decide('Call 2.', []);
        $this->serverGemini()->decide('Call 3.', []);
        $this->serverGemini()->decide('Call 4 routes directly to fallback.', []);

        // Next Pacific calendar day resets proactive counters.
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 0, 2, 0, 'America/Los_Angeles'));
        $this->serverGemini()->decide('Call 5 next day.', []);

        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
            [self::FALLBACK, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
        ], $this->recordedAttempts());
    }

    public function test_rpm_429_cools_down_slot_for_at_least_sixty_seconds_and_rotates_without_burst_retrying(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        $rpmError = [
            'error' => [
                'code' => 429,
                'status' => 'RESOURCE_EXHAUSTED',
                'message' => 'Requests per minute quota exceeded.',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                        'violations' => [[
                            'quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier',
                            'quotaValue' => '5',
                        ]],
                    ],
                    [
                        '@type' => 'type.googleapis.com/google.rpc.RetryInfo',
                        'retryDelay' => '12s',
                    ],
                ],
            ],
        ];
        Http::fake([
            self::PREFERRED => Http::sequence()
                ->push($rpmError, 429)
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($this->geminiDecision())
                ->push($this->geminiDecision()),
        ]);

        $this->serverGemini()->decide('Call 1.', []);
        $this->travel(59)->seconds();
        $this->serverGemini()->decide('Call 2 during cooldown.', []);
        $this->serverGemini()->decide('Call 3 still skips K1.', []);
        $this->travel(2)->seconds();
        $this->serverGemini()->decide('Call 4 after 61s cooldown.', []);

        Sleep::assertNeverSlept();
        $this->assertSame([
            [self::PREFERRED, self::KEYS[0]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
            [self::PREFERRED, self::KEYS[1]],
            [self::PREFERRED, self::KEYS[2]],
        ], $this->recordedAttempts());
        $this->assertFalse(app(GeminiPoolState::class)->isSlotCooledDown('gemini-preferred-model', app(GeminiPoolState::class)->keyFingerprint(self::KEYS[0])));
    }

    public function test_proactive_rpm_pacing_is_shared_between_decide_and_tool_turn_and_prefers_ready_keys(): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config([
            'autoqa.gemini_tool_pace_ms' => 12_000,
            'autoqa.browser_worker_token' => 'fixture-worker-token-32-characters',
        ]);
        $t0 = now()->getPreciseTimestamp(3) / 1000.0;
        $timeline = [];
        $toolEndpoint = 'http://127.0.0.1:3001/internal/gemini-turn';
        $signed = '{"role":"model","parts":[{"functionCall":{"name":"inspect_page","args":{}}}]}';
        Http::fake([
            self::PREFERRED => function (Request $request) use (&$timeline, $t0) {
                $timeline[] = ['kind' => 'decide', 'key' => $request->header('x-goog-api-key')[0], 't' => round((now()->getPreciseTimestamp(3) / 1000.0) - $t0, 1)];

                return Http::response($this->geminiDecision());
            },
            $toolEndpoint => function (Request $request) use (&$timeline, $t0, $signed) {
                $timeline[] = ['kind' => 'tool', 'key' => $request['api_key'], 't' => round((now()->getPreciseTimestamp(3) / 1000.0) - $t0, 1)];

                return Http::response(['assistant' => $signed, 'calls' => [['name' => 'inspect_page', 'id' => null, 'arguments' => []]]]);
            },
        ]);

        $this->serverGemini()->decide('Call 1.', []);
        $this->serverGemini()->toolTurn('Review.', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 60, static fn () => null);
        $this->serverGemini()->decide('Call 3.', []);
        $this->serverGemini()->decide('Call 4 paces calmly on K1.', []);

        $this->assertSame([
            ['kind' => 'decide', 'key' => self::KEYS[0], 't' => 0.0],
            ['kind' => 'tool', 'key' => self::KEYS[1], 't' => 0.0],
            ['kind' => 'decide', 'key' => self::KEYS[2], 't' => 0.0],
            ['kind' => 'decide', 'key' => self::KEYS[0], 't' => 12.5],
        ], $timeline);
    }

    public function test_personal_gemini_never_touches_managed_pool_cursor_counters_or_cooldowns(): void
    {
        config([
            'autoqa.gemini_rpd_limits' => ['gemini-preferred-model' => 1],
            'autoqa.browser_worker_token' => 'fixture-worker-token-32-characters',
        ]);
        $personalUrl = self::GOOGLE_MODELS.'gemini-preferred-model:generateContent';
        $toolEndpoint = 'http://127.0.0.1:3001/internal/gemini-turn';
        Http::fake([
            $personalUrl => Http::sequence()
                ->push(['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Per day limit exceeded']], 429)
                ->push($this->geminiDecision()),
            $toolEndpoint => Http::response(['error' => ['status' => 429, 'issue' => 'daily_quota']]),
        ]);

        $personalUser = User::factory()->make([
            'model_provider' => 'gemini',
            'model_name' => 'gemini-preferred-model',
            'model_api_key' => 'personal-only-key',
        ]);
        $personalClient = app(ModelClient::class)->forUser($personalUser);

        try {
            $personalClient->decide('Personal check.', []);
            $this->fail('Expected personal 429.');
        } catch (RuntimeException) {
        }

        try {
            $personalClient->toolTurn('Personal tool.', '{}', [], GuidedBrowserReview::tools(), microtime(true) + 10, static fn () => null);
            $this->fail('Expected personal tool 429.');
        } catch (RuntimeException) {
        }

        $state = app(GeminiPoolState::class);
        $this->assertSame(0, $state->cursor(self::KEYS));
        foreach (self::KEYS as $key) {
            $fp = $state->keyFingerprint($key);
            $this->assertSame(0, $state->dailyRequestCount('gemini-preferred-model', $fp));
            $this->assertFalse($state->isSlotDailyExhausted('gemini-preferred-model', $fp));
            $this->assertFalse($state->isSlotCooledDown('gemini-preferred-model', $fp));
        }

        // Managed client still starts cleanly at K1 on gemini-preferred-model.
        $this->assertSame(self::DECISION, $this->serverGemini()->decide('Managed check.', []));
        $this->assertSame([
            [$personalUrl, 'personal-only-key'],
            [$toolEndpoint, null],
            [$personalUrl, self::KEYS[0]],
        ], $this->recordedAttempts());
    }

    private function serverGemini(): ModelClient
    {
        return app(ModelClient::class)->forUser(User::factory()->make(['model_provider' => 'server_gemini']));
    }

    /**
     * @param  array<string, string>  $decision
     * @return array{candidates: list<array{finishReason: string, content: array{parts: list<array{text: string}>}}>}
     */
    private function geminiDecision(array $decision = self::DECISION): array
    {
        return ['candidates' => [[
            'finishReason' => 'STOP',
            'content' => ['parts' => [['text' => json_encode($decision, JSON_THROW_ON_ERROR)]]],
        ]]];
    }

    /** @return array{choices: list<array{finish_reason: string, message: array{content: string}}>}>} */
    private function senopatiDecision(): array
    {
        return ['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => json_encode(self::DECISION, JSON_THROW_ON_ERROR)],
        ]]];
    }

    /** @return list<array{string, ?string}> */
    private function recordedAttempts(): array
    {
        return Http::recorded()->map(fn (array $attempt): array => [
            $attempt[0]->url(), $attempt[0]->header('x-goog-api-key')[0] ?? null,
        ])->all();
    }
}
