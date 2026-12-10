<?php

namespace App\Models;

use App\Services\QaSectors;
use App\Services\RunTimeEstimator;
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

    public const TERMINAL_STATUSES = [
        'completed',
        'blocked',
        'failed',
        'cancelled',
        'report_ready',
        'suggestion_ready',
        'ready_to_publish',
        'ready_for_review',
        'verification_failed',
        'needs_configuration',
    ];

    public const REVIEW_DEPTHS = ['standard', 'extended'];

    public function isFinished(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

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

    public function hasSandboxVerifiedPatch(string $source): bool
    {
        $verification = $this->verification ?? [];

        return ! empty($this->patch_files)
            && $this->base_sha === $source
            && (($verification['sandbox_verified'] ?? false) === true || ($verification['status'] ?? null) === 'sandbox_passed');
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

    /**
     * Build structured live progress metadata for an active run.
     *
     * @return array{
     *     stages: list<array{key: string, label: string, state: 'done'|'active'|'pending'}>,
     *     current_stage: string,
     *     percent: int,
     *     activity: string,
     *     steps_count: int,
     *     pages_audited: int,
     *     files_audited: int,
     *     findings_count: int,
     *     started_at_iso: ?string,
     *     estimate_key: string,
     *     feed: list<array<string, mixed>>,
     * }
     */
    public function progressSummary(): array
    {
        $progress = is_array($this->report['progress'] ?? null) ? $this->report['progress'] : [];
        $sectors = $this->qaSectors();
        $hasRepository = filled($this->project?->repository_url);
        $needsBrowser = ! $this->advanced || QaSectors::needsBrowser($sectors);
        $needsRepository = $hasRepository && (! $this->advanced || QaSectors::needsRepository($sectors));
        $canRepair = $this->run_mode === self::CHECK_AND_FIX && $hasRepository;

        $stageKeys = ['queued'];
        if ($needsBrowser) {
            $stageKeys[] = 'scanning_website';
        }
        if ($needsRepository) {
            $stageKeys[] = 'auditing_source';
        }
        if ($canRepair) {
            $stageKeys[] = 'diagnosing_repairing';
            $stageKeys[] = 'verifying_publishing';
        }

        $fallbackStage = match ($this->status) {
            'queued' => 'queued',
            'testing' => in_array('scanning_website', $stageKeys, true) ? 'scanning_website' : ($stageKeys[1] ?? 'queued'),
            'diagnosing', 'repairing' => in_array('diagnosing_repairing', $stageKeys, true) ? 'diagnosing_repairing' : end($stageKeys),
            'publication_queued', 'publishing' => in_array('verifying_publishing', $stageKeys, true) ? 'verifying_publishing' : end($stageKeys),
            default => $stageKeys[0],
        };

        $recordedStage = is_string($progress['stage'] ?? null) ? $progress['stage'] : null;
        $currentStage = $recordedStage !== null && in_array($recordedStage, $stageKeys, true)
            ? $recordedStage
            : (string) $fallbackStage;

        $currentIndex = array_search($currentStage, $stageKeys, true);
        $currentIndex = is_int($currentIndex) ? $currentIndex : 0;

        $stages = [];
        foreach ($stageKeys as $index => $key) {
            $state = match (true) {
                $index < $currentIndex => 'done',
                $index === $currentIndex => 'active',
                default => 'pending',
            };
            $stages[] = [
                'key' => $key,
                'label' => __('ui.run_progress.stages.'.$key),
                'state' => $state,
            ];
        }

        $stepsCount = $this->steps->count();
        $basePercent = match ($currentStage) {
            'queued' => 8,
            'scanning_website' => min(42, 18 + ($stepsCount * 4)),
            'auditing_source' => 56,
            'diagnosing_repairing' => min(80, 68 + ($stepsCount * 2)),
            'verifying_publishing' => 90,
            default => 12,
        };
        $recordedPercent = is_int($progress['percent'] ?? null) ? $progress['percent'] : null;
        $percent = $recordedPercent !== null ? max(5, min(98, $recordedPercent)) : $basePercent;

        $latestStepSummary = $this->steps->last()?->summary;
        $activity = is_string($progress['activity'] ?? null) && $progress['activity'] !== ''
            ? $progress['activity']
            : ($latestStepSummary ?: match ($this->status) {
                'queued' => __('ui.browser_stage.queued'),
                'testing' => $stepsCount > 0 ? __('ui.browser_stage.testing', ['number' => $stepsCount]) : __('ui.browser_stage.opening'),
                'diagnosing' => __('ui.browser_stage.diagnosing'),
                'repairing' => __('ui.browser_stage.repairing'),
                'publication_queued', 'publishing' => __('ui.browser_stage.publishing'),
                default => __('ui.browser_stage.opening'),
            });

        $pagesAudited = (int) ($progress['pages_audited'] ?? count($this->report['checked_pages'] ?? []));
        $filesAudited = (int) ($progress['files_audited'] ?? ($this->report['audit']['repository']['files_reviewed'] ?? 0));
        $findingsCount = $this->findings->count();

        $agentFeed = is_array($this->report['agent_feed'] ?? null) ? $this->report['agent_feed'] : null;
        $progressFeed = is_array($progress['feed'] ?? null) ? $progress['feed'] : null;
        $rawFeed = $this->isFinished() && $agentFeed !== null && $agentFeed !== []
            ? $agentFeed
            : ($progressFeed ?? $agentFeed ?? []);
        $feed = is_array($rawFeed) ? array_values(array_filter($rawFeed, 'is_array')) : [];

        $summary = [
            'stages' => $stages,
            'current_stage' => $currentStage,
            'percent' => $percent,
            'activity' => $activity,
            'steps_count' => $stepsCount,
            'pages_audited' => $pagesAudited,
            'files_audited' => $filesAudited,
            'findings_count' => $findingsCount,
            'started_at_iso' => ($this->started_at ?? $this->created_at)?->toIso8601String(),
            'estimate_key' => $this->run_mode === self::CHECK_AND_FIX
                ? 'check_and_fix'
                : ($this->review_depth === 'extended' ? 'extended' : 'standard'),
            'feed' => $feed,
        ];
        $summary['estimate'] = app(RunTimeEstimator::class)->estimate($this, $summary);

        return $summary;
    }
}
