<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $catalog = require resource_path('qa-rules-v2.php');
        foreach ($catalog as $sector => $profile) {
            $rules = [];
            foreach ($profile['surfaces'] as $surface => $context) {
                foreach ($profile['criteria'] as [$key, $severity, $title, $check, $remediation]) {
                    $rules[] = [
                        'id' => $sector.'.v2-'.$surface.'-'.$key,
                        'sector' => $sector,
                        'scope' => $profile['scope'],
                        'severity' => $severity,
                        'mode' => 'guidance',
                        'title' => $title.' · '.$context,
                        'check' => 'Review '.$context.'. Confirm that '.$check.'.',
                        'remediation' => $remediation,
                    ];
                }
            }
            foreach (array_chunk($rules, 100) as $batch) {
                DB::table('qa_rules')->insert($batch);
            }
        }

        DB::table('qa_rules')->insert([
            $this->readabilityRule('function-length', 'Long PHP function', 'Flag named functions or methods occupying more than 70 lines.', 'Extract separate operations where they have distinct responsibilities and keep the calling path easy to follow.'),
            $this->readabilityRule('parameter-count', 'Long PHP parameter list', 'Flag declarations with more than six parameters, including promoted constructor parameters.', 'Group related business values when they share an invariant or split unrelated responsibilities. Keep externally defined signatures compatible.'),
            $this->readabilityRule('block-nesting', 'Deeply nested PHP function', 'Flag named functions or methods containing more than four nested brace blocks.', 'Use early exits or extract a coherent step to reduce nesting. Verify the order of side effects with a regression test.'),
        ]);
    }

    public function down(): void
    {
        DB::table('qa_rules')->where('id', 'like', '%.v2-%')->delete();
        DB::table('qa_rules')->whereIn('id', [
            'readability.php-function-length',
            'readability.php-parameter-count',
            'readability.php-block-nesting',
        ])->delete();
    }

    /** @return array{id: string, sector: string, scope: string, severity: string, mode: string, title: string, check: string, remediation: string} */
    private function readabilityRule(string $key, string $title, string $check, string $remediation): array
    {
        return [
            'id' => 'readability.php-'.$key, 'sector' => 'readability', 'scope' => 'source', 'severity' => 'low',
            'mode' => 'automated', 'title' => $title, 'check' => $check, 'remediation' => $remediation,
        ];
    }
};
