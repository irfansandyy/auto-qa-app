<?php

namespace App\Http\Controllers;

use App\Models\QaRun;
use App\Services\ReportAnalytics;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class ReportPdfController extends Controller
{
    public function __invoke(QaRun $run, ReportAnalytics $analytics): Response
    {
        abort_unless($run->project?->user_id === auth()->id(), 404);
        $data = $analytics->forRun($run);
        $brief = Cache::get($analytics->cacheKey($run, $data));
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.pdf', compact('run', 'data', 'brief'))->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="qa-run-'.$run->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
