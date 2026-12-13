<?php

namespace App\Services;

use App\Models\QaRun;

class RunReport
{
    public function markdown(QaRun $run): string
    {
        $run->loadMissing(['project', 'findings']);
        $summary = $run->report['summary'] ?? null;

        $lines = [
            '# Laporan QA: run #'.$run->number,
            '',
            '- Status: '.$this->clean($run->status),
            '- Dibuat: '.$run->created_at?->toDateTimeString(),
            '- Tujuan: '.$this->clean($run->goal),
            '- Perilaku yang diharapkan: '.$this->clean($run->expected_behavior),
            '',
            '## Ringkasan',
            '',
            is_string($summary) ? $this->clean($summary) : 'Belum ada ringkasan.',
            '',
            '## Temuan ('.$run->findings->count().')',
        ];

        foreach ($run->findings as $finding) {
            array_push(
                $lines,
                '',
                '### ['.$this->clean($finding->severity).'] '.$this->clean($finding->title),
                '',
                '- Status: '.$this->clean($finding->status),
                '- Diharapkan: '.$this->clean($finding->expected),
                '- Kenyataan: '.$this->clean($finding->actual),
            );
        }

        if ($run->pr_url) {
            array_push($lines, '', 'Pull request: '.$this->clean($run->pr_url));
        }

        return implode("\n", $lines)."\n";
    }

    /** Teks dari website yang diuji tidak boleh membentuk heading atau HTML. */
    private function clean(?string $value): string
    {
        return str_replace('<', '&lt;', trim((string) preg_replace('/\s+/', ' ', (string) $value)));
    }
}
