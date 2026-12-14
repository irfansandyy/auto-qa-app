<?php

use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\GitHubConnectionController;
use App\Http\Controllers\ModelSettingsController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\ReportPdfController;
use App\Http\Controllers\RunReportController;
use App\Http\Controllers\UserRoleController;
use App\Livewire\Dashboard;
use App\Models\Project;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'));
Route::get('/docs/github-app', fn (): View => view('docs.github-app', [
    'installationUrl' => GitHubAppClient::installationUrl(),
]))->name('docs.github-app');

Route::middleware('auth')->group(function () {
    Route::post('/settings/model', [ModelSettingsController::class, 'update'])->name('settings.model');
    Route::post('/settings/preferences', PreferencesController::class)->name('settings.preferences');
    Route::get('/settings/profile-photo', [ProfilePhotoController::class, 'show'])->name('settings.profile-photo.show');
    Route::post('/settings/profile-photo', [ProfilePhotoController::class, 'update'])->name('settings.profile-photo.update');
    Route::delete('/settings/profile-photo', [ProfilePhotoController::class, 'destroy'])->name('settings.profile-photo.destroy');
    Route::post('/settings/github/connect', [GitHubConnectionController::class, 'connect'])->name('settings.github.connect');
    Route::get('/settings/github/callback', [GitHubConnectionController::class, 'callback'])->name('settings.github.callback');
    Route::delete('/settings/github', [GitHubConnectionController::class, 'disconnect'])->name('settings.github.disconnect');
    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/projects/{projectId}/{section}/{runId?}', function (Request $request, int $projectId, string $section, ?int $runId = null) {
        $project = Project::query()->where('user_id', $request->user()->id)->findOrFail($projectId);
        $selected = $runId ?? ($request->integer('run') ?: null);
        $reference = null;
        if ($selected !== null) {
            abort_unless(in_array($section, ['runs', 'changes'], true), 404);
            $reference = $project->runs()->findOrFail($selected)->publicReference();
        }

        return redirect()->route('projects.workspace', [$project, $section, $reference,
            ...$request->except(['projectSlug', 'section', 'runId', 'run'])]);
    })->whereNumber(['projectId', 'runId'])->whereIn('section', ['runs', 'rules', 'files', 'changes', 'git', 'pull-requests'])
        ->name('projects.legacy');
    Route::get('/projects/{projectSlug}/{section}/{runId}', function (Request $request, string $projectSlug, string $section, int $runId) {
        $project = Project::query()->where('user_id', $request->user()->id)->where('slug', $projectSlug)->firstOrFail();
        $run = $project->runs()->findOrFail($runId);

        return redirect()->route('projects.workspace', [$project, $section, $run->publicReference(),
            ...$request->except(['projectSlug', 'section', 'runId', 'run'])]);
    })->where('projectSlug', '[a-z0-9-]+')->whereIn('section', ['runs', 'changes'])->whereNumber('runId');
    Route::get('/projects/{projectSlug}/{section}/{runId?}', Dashboard::class)
        ->where('projectSlug', '[a-z0-9-]+')->where('runId', 'run-[1-9][0-9]{0,18}')->whereIn('section', ['runs', 'rules', 'files', 'changes', 'git', 'pull-requests'])
        ->name('projects.workspace');
    Route::get('/runs/{run}/report.md', RunReportController::class)->name('runs.report');
    Route::get('/runs/{run}/report.pdf', ReportPdfController::class)->name('runs.report.pdf');
    Route::get('/runs/{run}/activity', [EvidenceController::class, 'liveActivity'])->name('runs.activity');
    Route::get('/runs/{run}/guided-trace', [EvidenceController::class, 'guidedTrace'])->name('runs.guided-trace');
    Route::get('/runs/{run}/evidence/{filename}', EvidenceController::class)
        ->where('filename', 'browser-[a-zA-Z0-9-]+\.(png|zip)')
        ->name('runs.evidence');
});

Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/admin/users', [UserRoleController::class, 'index'])->name('admin.users');
    Route::put('/admin/users/{user}', [UserRoleController::class, 'update'])->name('admin.users.update');
});

require __DIR__.'/auth.php';
