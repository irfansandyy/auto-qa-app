<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\MasterPlanner;
use App\Services\ModelClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MasterPlannerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_browser_master_planner_synthesizes_dynamic_prompt_in_one_consolidated_call_and_persists_plan(): void
    {
        config([
            'autoqa.master_planner_enabled' => true,
            'autoqa.gemini_api_keys' => ['managed-planner-key'],
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
        ]);
        Http::preventStrayRequests();

        $planJson = json_encode([
            'stack_summary' => 'Laravel 11 + Livewire 3 dashboard with registration and task sorting.',
            'system_prompt_addendum' => 'Verify sort order transitions, inline validation errors, and keyboard focus across /dashboard and /register. Do not leak super-secret-password.',
            'priority_flows' => ['Verify task sort dropdown on /dashboard', 'Exercise registration validation on /register'],
            'routes_to_visit' => ['/dashboard', '/register', '/login'],
            'edge_cases' => ['Check 375px horizontal overflow on tables', 'Verify contrast on badge pills'],
            'min_recommended_actions' => 14,
        ], JSON_THROW_ON_ERROR);

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:generateContent';
        $observedTimeout = null;
        Http::fake([
            $url => function (Request $request, array $options) use (&$observedTimeout, $planJson) {
                $observedTimeout = $options['timeout'] ?? null;

                return Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [['text' => $planJson]]],
                    ]],
                ]);
            },
        ]);

        $user = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($user)->create(['website_url' => 'https://demo.example.test']);
        $run = QaRun::factory()->for($project)->create();

        $planner = app(MasterPlanner::class);
        $model = app(ModelClient::class)->forUser($user);
        $plan = $planner->planBrowserReview($run, $model, [
            'website_url' => 'https://demo.example.test',
            'focus' => ['ui', 'ux', 'security'],
            'source' => ['files' => ['composer.json', 'routes/web.php']],
        ], ['super-secret-password']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $url
            && ($request['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'high'
            && ($request['generationConfig']['maxOutputTokens'] ?? null) === 65_536);
        $this->assertIsInt($observedTimeout);
        $this->assertLessThanOrEqual(180, $observedTimeout);

        $this->assertNotNull($plan);
        $this->assertSame(14, $plan['min_recommended_actions']);
        $this->assertStringNotContainsString('super-secret-password', $plan['system_prompt_addendum']);
        $this->assertStringContainsString('[redacted]', $plan['system_prompt_addendum']);

        $composed = $planner->composeSystemPrompt('BASE SAFETY PROMPT', $plan, 'browser');
        $this->assertStringStartsWith('BASE SAFETY PROMPT', $composed);
        $this->assertStringContainsString('Laravel 11 + Livewire 3', $composed);
        $this->assertStringContainsString('at least 14 meaningful browser actions', $composed);

        $this->assertSame($plan['stack_summary'], $run->fresh()->report['master_plan']['browser']['stack_summary']);
    }

    public function test_repair_master_planner_plans_multi_file_and_dependency_fixes_with_sandbox_commands(): void
    {
        config([
            'autoqa.master_planner_enabled' => true,
            'autoqa.gemini_api_keys' => ['managed-planner-key'],
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
        ]);
        Http::preventStrayRequests();

        $planJson = json_encode([
            'stack_summary' => 'Laravel 11.15.0 on PHP 8.4 with outdated laravel/framework and missing security headers.',
            'system_prompt_addendum' => 'Batch read manifests and controllers, upgrade laravel/framework in sandbox, add SecurityHeaders middleware, and fix CSS overflow.',
            'finding_plans' => [
                [
                    'finding_ids' => [1, 2, 3],
                    'category' => 'dependency',
                    'strategy' => 'Upgrade laravel/framework constraint in composer.json and run composer update laravel/framework --with-all-dependencies in sandbox.',
                    'files_to_modify' => ['composer.json', 'composer.lock'],
                    'dependency_actions' => ['composer update laravel/framework --with-all-dependencies'],
                ],
                [
                    'finding_ids' => [4],
                    'category' => 'security',
                    'strategy' => 'Create App\\Http\\Middleware\\SecurityHeaders and register it in bootstrap/app.php.',
                    'files_to_modify' => ['app/Http/Middleware/SecurityHeaders.php', 'bootstrap/app.php'],
                    'dependency_actions' => [],
                ],
            ],
            'sandbox_commands' => ['composer update laravel/framework --with-all-dependencies', 'php artisan test'],
            'verification_plan' => 'Run composer audit, php -l on edited files, and php artisan test inside the isolated sandbox.',
            'edge_cases_to_guard' => ['Keep existing auth routes intact', 'Ensure CSP allows Vite assets'],
        ], JSON_THROW_ON_ERROR);

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:generateContent';
        Http::fake([
            $url => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => $planJson]]],
                ]],
            ]),
        ]);

        $user = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create();

        $planner = app(MasterPlanner::class);
        $plan = $planner->planRepair($run, app(ModelClient::class)->forUser($user), [
            'findings' => [['id' => 1, 'title' => 'Outdated laravel/framework']],
            'sandbox_available' => true,
        ]);

        Http::assertSentCount(1);
        $this->assertNotNull($plan);
        $this->assertCount(2, $plan['finding_plans']);
        $this->assertSame(['composer update laravel/framework --with-all-dependencies', 'php artisan test'], $plan['sandbox_commands']);

        $composed = $planner->composeSystemPrompt('BASE REPAIR PROMPT', $plan, 'repair');
        $this->assertStringStartsWith('BASE REPAIR PROMPT', $composed);
        $this->assertStringContainsString('composer update laravel/framework --with-all-dependencies', $composed);
        $this->assertStringContainsString('app/Http/Middleware/SecurityHeaders.php', $composed);
        $this->assertSame($plan['verification_plan'], $run->fresh()->report['master_plan']['repair']['verification_plan']);
    }

    public function test_master_planner_degrades_gracefully_when_disabled_or_provider_fails(): void
    {
        $user = User::factory()->create(['model_provider' => 'server_gemini']);
        $project = Project::factory()->for($user)->create();
        $run = QaRun::factory()->for($project)->create();
        $planner = app(MasterPlanner::class);

        config(['autoqa.master_planner_enabled' => false]);
        Http::preventStrayRequests();
        $this->assertNull($planner->planBrowserReview($run, app(ModelClient::class)->forUser($user), []));
        $this->assertSame('BASE', $planner->composeSystemPrompt('BASE', null, 'browser'));

        config([
            'autoqa.master_planner_enabled' => true,
            'autoqa.gemini_api_keys' => ['managed-planner-key'],
            'autoqa.gemini_models' => ['gemini-4-hydrogen'],
            'autoqa.gemini_tool_pace_ms' => 0,
            'autoqa.senopati_api_key' => null,
        ]);
        Http::fake(['*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);

        $this->assertNull($planner->planRepair($run, app(ModelClient::class)->forUser($user), []));
    }
}
