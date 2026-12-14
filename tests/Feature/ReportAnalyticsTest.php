<?php

namespace Tests\Feature;

use App\Livewire\ReportBrief;
use App\Models\QaRun;
use App\Models\User;
use App\Services\ModelClient;
use App\Services\ReportAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReportAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function sample(): QaRun
    {
        $first = QaRun::factory()->create(['status' => 'report_ready', 'report' => ['guided_scenarios' => [['status' => 'failed']]]]);
        $run = QaRun::factory()->create(['project_id' => $first->project_id, 'status' => 'completed', 'report' => ['guided_scenarios' => [['status' => 'passed'], ['status' => 'failed'], ['status' => 'not_tested']]]]);
        $run->findings()->create(['title' => 'Form validation', 'severity' => 'high', 'status' => 'observed', 'expected' => 'Validation message', 'actual' => 'Server error']);

        return $run;
    }

    public function test_scoring_and_comparison(): void
    {
        $service = app(ReportAnalytics::class);
        $empty = $service->forRun(QaRun::factory()->create());
        $this->assertNull($empty['score']);
        $this->assertNull($empty['previous']);
        $data = $service->forRun($this->sample());
        $this->assertEquals(50, $data['score']);
        $this->assertEquals(50, $data['delta']);
        $this->assertSame(1, $data['skipped']);
        $this->assertSame(1, $data['severity']['high']);
    }

    public function test_pdf_download_and_access(): void
    {
        $run = $this->sample();
        $url = route('runs.report.pdf', $run);
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $response = $this->actingAs($run->project->user)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_brief_is_cached_and_owner_only(): void
    {
        $run = $this->sample();
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('decide')->once()->andReturn(['summary' => 'Half passed', 'recommendation' => 'Retest failed scenario']);
        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])
            ->call('generate')->assertSee('Half passed')->call('generate')->assertSee('Retest failed scenario');
        Livewire::actingAs(User::factory()->create())->test(ReportBrief::class, ['runId' => $run->id])->assertNotFound();
    }

    public function test_model_failure_keeps_report_available(): void
    {
        $run = $this->sample();
        $model = $this->mock(ModelClient::class);
        $model->shouldReceive('forUser')->once()->andReturnSelf();
        $model->shouldReceive('decide')->once()->andThrow(new \RuntimeException);
        Livewire::actingAs($run->project->user)->test(ReportBrief::class, ['runId' => $run->id])
            ->call('generate')->assertHasErrors('brief');
        $this->get(route('runs.report.pdf', $run))->assertOk();
    }
}
