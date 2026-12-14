<?php

namespace Tests\Feature;

use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Report downloads (Markdown, PDF and guided-run diagnostics) are private to the
 * project owner and must never be cached by shared caches or sniffed as HTML.
 */
class ReportDownloadsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_markdown_report_is_a_private_attachment(): void
    {
        $run = QaRun::factory()->create();

        $this->actingAs($run->project->user)->get(route('runs.report', $run))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="qa-run-'.$run->id.'.md"')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_pdf_report_is_a_private_attachment(): void
    {
        $run = QaRun::factory()->create(['status' => 'completed']);

        $this->actingAs($run->project->user)->get(route('runs.report.pdf', $run))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="qa-run-'.$run->id.'.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_guests_are_sent_to_login_for_every_download(): void
    {
        $run = QaRun::factory()->create(['report' => ['guided_trace' => []]]);

        foreach (['runs.report', 'runs.report.pdf', 'runs.guided-trace'] as $route) {
            $this->get(route($route, $run))->assertRedirect(route('login'));
        }
    }

    public function test_other_users_cannot_download_any_report(): void
    {
        $run = QaRun::factory()->create(['report' => ['guided_trace' => [['event' => 'model_attempt']]]]);
        $other = User::factory()->create();

        foreach (['runs.report', 'runs.report.pdf', 'runs.guided-trace'] as $route) {
            $this->actingAs($other)->get(route($route, $run))->assertNotFound();
        }
    }

    public function test_unknown_run_returns_not_found(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['runs.report', 'runs.report.pdf', 'runs.guided-trace'] as $route) {
            $this->get(route($route, 999999))->assertNotFound();
        }
    }

    public function test_guided_trace_is_not_found_when_run_has_no_trace(): void
    {
        $withoutReport = QaRun::factory()->create(['report' => null]);
        $invalidTrace = QaRun::factory()->for($withoutReport->project)->create(['report' => ['guided_trace' => 'not-a-list']]);

        $this->actingAs($withoutReport->project->user);
        $this->get(route('runs.guided-trace', $withoutReport))->assertNotFound();
        $this->get(route('runs.guided-trace', $invalidTrace))->assertNotFound();
    }

    public function test_owner_downloads_guided_trace_with_steps_in_sequence_order(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $events = [
            ['event' => 'model_attempt', 'model' => 'gemini'],
            ['event' => 'worker_failed', 'reason' => 'timeout'],
        ];
        $run = QaRun::factory()->create(['report' => ['guided_trace' => $events]]);
        $run->steps()->create(['sequence' => 2, 'kind' => 'action', 'summary' => 'Clicked checkout',
            'data' => ['preview_artifact' => 'browser-step-2.png']]);
        $run->steps()->create(['sequence' => 1, 'kind' => 'navigate', 'summary' => 'Opened home page', 'data' => null]);

        $response = $this->actingAs($run->project->user)->get(route('runs.guided-trace', $run))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Disposition', 'attachment; filename="guided-run-'.$run->id.'-trace.json"')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');

        $response->assertExactJson([
            'run' => $run->id,
            'events' => $events,
            'steps' => [
                ['step' => 1, 'kind' => 'navigate', 'summary' => 'Opened home page',
                    'time' => '2026-12-14T10:00:00.000000Z', 'screenshot' => null],
                ['step' => 2, 'kind' => 'action', 'summary' => 'Clicked checkout',
                    'time' => '2026-12-14T10:00:00.000000Z', 'screenshot' => 'browser-step-2.png'],
            ],
        ]);
        Carbon::setTestNow();
    }

    public function test_guided_trace_with_empty_events_is_still_downloadable(): void
    {
        $run = QaRun::factory()->create(['report' => ['guided_trace' => []]]);

        $this->actingAs($run->project->user)->get(route('runs.guided-trace', $run))
            ->assertOk()
            ->assertExactJson(['run' => $run->id, 'steps' => [], 'events' => []]);
    }

    public function test_guided_trace_does_not_leak_diagnostic_id_or_credentials(): void
    {
        $run = QaRun::factory()->create([
            'report' => ['guided_trace' => [['event' => 'model_attempt']]],
            'target_credentials' => ['password' => 'super-secret-password'],
        ]);

        $content = $this->actingAs($run->project->user)->get(route('runs.guided-trace', $run))->getContent();

        $this->assertStringNotContainsString($run->diagnostic_id, $content);
        $this->assertStringNotContainsString('super-secret-password', $content);
    }
}
