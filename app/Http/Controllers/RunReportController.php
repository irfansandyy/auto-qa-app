<?php

namespace App\Http\Controllers;

use App\Models\QaRun;
use App\Services\RunReport;
use Symfony\Component\HttpFoundation\Response;

class RunReportController extends Controller
{
    public function __invoke(QaRun $run, RunReport $report): Response
    {
        abort_unless($run->project?->user_id === auth()->id(), 404);

        return response($report->markdown($run), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="qa-run-'.$run->id.'.md"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
