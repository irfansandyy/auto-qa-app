<?php

namespace App\Console\Commands;

use App\Models\QaRun;
use App\Services\RunReport;
use Illuminate\Console\Command;

class ExportQaReport extends Command
{
    protected $signature = 'qa:report {run : ID run}';

    protected $description = 'Cetak laporan Markdown dari sebuah QA run';

    public function handle(RunReport $report): int
    {
        $run = QaRun::find($this->argument('run'));
        if ($run === null) {
            $this->error('Run tidak ditemukan.');

            return self::FAILURE;
        }
        $this->line($report->markdown($run));

        return self::SUCCESS;
    }
}
