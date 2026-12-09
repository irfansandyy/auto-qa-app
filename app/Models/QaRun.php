<?php

namespace App\Models;

use App\Services\QaSectors;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class QaRun extends Model
{
    use HasFactory;

    public const AUTOMATIC_GOAL = 'Check the starting page and a small sample of visible same-site links.';

    public const AUTOMATIC_EXPECTED_BEHAVIOR = 'The checked pages load and render without server errors.';

    public const ADVANCED_GOAL = 'Review the website at desktop and mobile widths, its public response configuration, and the approved repository where available.';

    public const CHECKS_ONLY = 'checks_only';

    public const CHECK_AND_FIX = 'check_and_fix';

    public const PUBLICATION_MODES = ['draft', 'review_first', 'auto_merge'];

    public const REVIEW_DEPTHS = ['standard', 'extended'];

    protected $guarded = ['id', 'number', 'diagnostic_id'];

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $project = $this->project()->getQuery();
            $project->increment('run_sequence');
            $this->number = $project->value('run_sequence');
            $this->diagnostic_id ??= (string) Str::uuid();

            return parent::save($options);
        }, attempts: 5);
    }

    protected $hidden = ['target_credentials', 'diagnostic_id'];

    public function publicReference(): string
    {
        return 'run-'.$this->number;
    }

    public function hasVerifiedPatch(string $source): bool
    {
        $verification = $this->verification ?? [];
        $gates = ['baseline_suite', 'baseline_regression_assertion', 'patched_regression', 'patched_suite', 'original_replay', 'control_replay'];

        return ! empty($this->patch_files)
            && ($verification['passed'] ?? false) === true
            && ($verification['source_sha'] ?? null) === $source
            && ($verification['patch_sha256'] ?? null) === hash('sha256', json_encode($this->patch_files))
            && collect($gates)->every(fn (string $gate): bool => ($verification[$gate] ?? null) === true);
    }

    protected function casts(): array
    {
        return ['automatic' => 'boolean', 'advanced' => 'boolean', 'patch_files' => 'array', 'verification' => 'array', 'report' => 'array', 'qa_sectors' => 'array',
            'allow_test_writes' => 'boolean', 'target_credentials' => 'encrypted:array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** @return list<string> */
    public function qaSectors(): array
    {
        return QaSectors::selected($this->qa_sectors);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RunStep::class, 'run_id')->orderBy('sequence');
    }

    public function repairCandidates(): HasMany
    {
        return $this->hasMany(RepairCandidate::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class, 'run_id');
    }
}
