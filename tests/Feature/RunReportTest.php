<?php

namespace Tests\Feature;

use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_download_report(): void
    {
        $run = QaRun::factory()->create();

        $this->actingAs($run->project->user)->get(route('runs.report', $run))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('Laporan QA', false);
    }

    public function test_other_user_cannot_download_report(): void
    {
        $run = QaRun::factory()->create();

        $this->actingAs(User::factory()->create())->get(route('runs.report', $run))->assertNotFound();
    }

    public function test_command_fails_for_unknown_run(): void
    {
        $this->artisan('qa:report', ['run' => 999999])->assertFailed();
    }
}
