<?php

namespace App\Http\Controllers;

use App\Models\QaRun;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class EvidenceController extends Controller
{
    public function liveActivity(QaRun $run): JsonResponse
    {
        abort_unless($run->project?->user_id === auth()->id(), 404);

        $run->loadMissing(['steps:id,run_id,sequence,summary', 'findings:id,run_id']);

        return response()->json([
            'run_id' => $run->id,
            'status' => $run->status,
            'finished' => $run->isFinished(),
            'progress' => $run->progressSummary(),
        ], headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function guidedTrace(QaRun $run): JsonResponse
    {
        abort_unless($run->project?->user_id === auth()->id(), 404);
        $events = $run->report['guided_trace'] ?? null;
        abort_unless(is_array($events), 404);

        $steps = $run->steps()->get(['sequence', 'kind', 'summary', 'data', 'created_at'])->map(fn ($step): array => [
            'step' => $step->sequence, 'kind' => $step->kind, 'summary' => $step->summary,
            'time' => $step->created_at?->toISOString(), 'screenshot' => $step->data['preview_artifact'] ?? null,
        ])->all();

        return response()->json(['run' => $run->id, 'steps' => $steps, 'events' => $events], headers: [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="guided-run-'.$run->id.'-trace.json"',
        ]);
    }

    public function __invoke(QaRun $run, string $filename): BinaryFileResponse
    {
        abort_unless($run->project?->user_id === auth()->id(), 404);
        abort_unless(preg_match('/\Abrowser-[a-zA-Z0-9-]+\.(png|zip)\z/', $filename, $match), 404);
        abort_unless($this->isRecorded($run, $filename), 404);

        $directory = storage_path('app/private/evidence');
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $root = realpath($directory);
        $resolved = realpath($path);

        abort_unless($root !== false && $resolved !== false
            && ! is_link($directory) && ! is_link($path)
            && is_file($resolved) && dirname($resolved) === $root, 404);

        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($match[1] === 'zip') {
            return response()->download($resolved, $filename, [
                ...$headers, 'Content-Type' => 'application/zip',
            ])->setPrivate();
        }

        return response()->file($resolved, [...$headers, 'Content-Type' => 'image/png'])
            ->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename)
            ->setPrivate();
    }

    private function isRecorded(QaRun $run, string $filename): bool
    {
        if ($run->findings()->where('evidence->artifact', $filename)->exists()
            || $run->findings()->where('evidence->preview_artifact', $filename)->exists()) {
            return true;
        }

        if (str_ends_with($filename, '.png') && $run->steps()->where('data->preview_artifact', $filename)->exists()) {
            return true;
        }

        if (str_ends_with($filename, '.png') && ($run->verification['visual_comparison']['after'] ?? null) === $filename) {
            return true;
        }

        $artifacts = $run->report['artifacts'] ?? [];
        if (! is_array($artifacts)) {
            return false;
        }
        foreach ($artifacts as $artifact) {
            if (is_array($artifact) && ($artifact['filename'] ?? null) === $filename) {
                return true;
            }
        }

        return false;
    }
}
