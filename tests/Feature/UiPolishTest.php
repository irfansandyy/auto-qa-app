<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class UiPolishTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_missing_page_uses_the_branded_not_found_screen(): void
    {
        $response = $this->get('/this-page-does-not-exist');

        $response->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('Back to workspace')
            ->assertSee('<title>404 · Page not found · TRACE</title>', false);
    }

    public function test_not_found_screen_follows_the_indonesian_locale(): void
    {
        app()->setLocale('id');

        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('Kembali ke workspace');
    }

    public function test_every_custom_status_page_renders(): void
    {
        foreach ([403, 404, 419, 429, 500, 503] as $code) {
            $html = view('errors.'.$code)->render();

            $this->assertStringContainsString('class="status-code"', $html, "Status page {$code} is missing its code");
            $this->assertStringContainsString(__('errors.'.$code.'.title'), $html);
        }
    }

    public function test_layout_declares_favicons_and_theme_color(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('favicon.svg', false)
            ->assertSee('apple-touch-icon.png', false)
            ->assertSee('name="theme-color"', false);

        $this->assertFileExists(public_path('favicon.svg'));
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
    }

    public function test_run_page_title_names_the_run_and_project(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'Title Demo']);
        $run = QaRun::factory()->for($project)->create(['status' => 'completed']);

        $this->actingAs($user)
            ->get(route('projects.workspace', [$project, 'runs', 'run-'.$run->number]))
            ->assertOk()
            ->assertSee('<title>Run #'.$run->number.' · Title Demo · TRACE</title>', false);
    }

    public function test_rules_page_title_names_the_panel(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'Title Demo']);

        $this->actingAs($user)
            ->get(route('projects.workspace', [$project, 'rules']))
            ->assertOk()
            ->assertSee('<title>Rule Engine · Title Demo · TRACE</title>', false);
    }
}
