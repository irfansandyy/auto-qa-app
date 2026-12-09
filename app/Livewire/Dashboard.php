<?php

namespace App\Livewire;

use App\Jobs\ExecuteQaRun;
use App\Models\Project;
use App\Models\QaRun;
use App\Services\BrowserWorker;
use App\Services\GitHub\GitHubAccount;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\RepositoryUrl;
use App\Services\GuidedRunInput;
use App\Services\ModelClient;
use App\Services\QaRuleCatalog;
use App\Services\QaSectors;
use App\Services\RepairPublication;
use App\Services\RepositoryAccess;
use App\Services\RuleExecution;
use App\Services\RunDiagnostics;
use App\Services\TargetPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use SensitiveParameter;

class Dashboard extends Component
{
    public const TERMINAL_STATUSES = [
        'completed', 'failed', 'cancelled', 'blocked', 'needs_configuration',
        'verification_failed', 'suggestion_ready', 'ready_for_review', 'ready_to_publish', 'report_ready',
    ];

    private const RULES_PER_PAGE = 18;

    private const PANELS = ['workspace', 'projects', 'rules', 'settings', ...RepositoryWorkspace::SECTIONS];

    #[Locked]
    public ?int $selectedProjectId = null;

    #[Locked]
    public ?int $selectedRunId = null;

    #[Locked]
    public ?int $editingProjectId = null;

    public string $panel = 'workspace';

    #[Locked]
    public ?int $repositoryRunId = null;

    #[Locked]
    public ?int $repositoryPullNumber = null;

    #[Locked]
    public ?int $repositoryCandidateId = null;

    public bool $showingProjectForm = false;

    public string $name = '';

    public string $repositoryUrl = '';

    public string $websiteUrl = '';

    public string $targetMode = 'public';

    public string $baseBranch = '';

    public string $deployedSha = '';

    public string $repairPolicy = 'verified_pr';

    public array $runSectors = QaRuleCatalog::SECTORS;

    #[Locked]
    public array $focusRuleIds = [];

    public string $runMode = QaRun::CHECKS_ONLY;

    public string $publicationMode = 'draft';

    public string $runGuidance = '';

    public string $reviewDepth = 'extended';

    public bool $allowTestWrites = false;

    public string $findingSector = 'all';

    public string $findingSeverity = 'all';

    #[Locked]
    public int $operatorId;

    #[Locked]
    public int $runPreferencesVersion = 0;

    #[Locked]
    public string $runRequestId;

    #[Locked]
    public bool $historicalRun = false;

    #[Locked]
    public ?string $runStatusVersion = null;

    #[Url(as: 'history', history: true)]
    public int $historyPage = 1;

    #[Url(as: 'q', history: true, except: '')]
    public string $ruleSearch = '';

    #[Url(as: 'sector', history: true, except: 'all')]
    public string $ruleSector = 'all';

    #[Url(as: 'severity', history: true, except: 'all')]
    public string $ruleSeverity = 'all';

    #[Url(as: 'execution', history: true, except: 'all')]
    public string $ruleExecution = 'all';

    #[Url(as: 'rule-page', history: true, except: 1)]
    public int $rulePage = 1;

    public ?string $notice = null;

    public ?array $connection = null;

    public function mount(?string $projectSlug = null, ?string $section = null, ?string $runId = null): void
    {
        $this->operatorId = auth()->id();
        $this->runRequestId = (string) Str::uuid();
        $requested = request()->integer('project');
        $first = $projectSlug !== null
            ? $this->projects()->where('slug', $projectSlug)->firstOrFail()
            : ($requested > 0 ? $this->projects()->findOrFail($requested) : $this->projects()->first());
        if ($first) {
            $this->selectProject($first->id);
        } else {
            $this->newProject();
        }
        $panel = $section === 'runs' ? 'workspace' : ($section ?? request()->query('panel'));
        if (is_string($panel) && in_array($panel, self::PANELS, true)) {
            abort_if($runId !== null && ! in_array($panel, ['workspace', 'changes'], true), 404);
            $id = $runId !== null
                ? $first->runs()->where('number', substr($runId, 4))->firstOrFail()->id
                : (request()->integer('run') ?: null);
            if ($id !== null && in_array($panel, ['workspace', 'changes'], true)) {
                $this->selectRun($id);
                RunDiagnostics::event($first->runs()->findOrFail($id), 'workspace', $panel === 'changes' ? 'changes_opened' : 'run_opened');
            }
            $this->historicalRun = $id !== null && $panel === 'workspace';
            $this->historyPage = max(1, min(5000, request()->integer('history', 1)));
            $this->setPanel($panel);
            $this->repositoryRunId = $panel === 'changes' ? $id : null;
            if ($this->repositoryRunId !== null && request()->integer('candidate') > 0) {
                $this->repositoryCandidateId = $this->selectedProject()->runs()->findOrFail($id)
                    ->repairCandidates()->findOrFail(request()->integer('candidate'))->id;
            }
            $this->repositoryPullNumber = $panel === 'pull-requests' ? (request()->integer('pull') ?: null) : null;
            if ($panel === 'rules') {
                $this->restoreRuleBrowseState();
            }
        }
        if ($first && $section === 'runs' && request()->query('setup') === 'repository') {
            $this->editProject($first->id);
        }
    }

    public function hydrate(): void
    {
        abort_unless(auth()->id() === $this->operatorId, 404);
        $locale = auth()->user()?->locale;
        app()->setLocale(in_array($locale, ['en', 'id'], true) ? $locale : 'en');
    }

    public function setPanel(string $panel): void
    {
        abort_unless(in_array($panel, self::PANELS, true), 404);
        $this->panel = $panel;
        $this->reset(['repositoryPullNumber', 'repositoryCandidateId', 'notice']);
        $this->repositoryRunId = $panel === 'changes' ? $this->selectedRunId : null;
    }

    public function switchProject(int $id): void
    {
        $panel = $this->panel;
        $this->selectProject($id);
        if (in_array($panel, ['rules', ...RepositoryWorkspace::SECTIONS], true)) {
            $this->setPanel($panel);
        }
    }

    public function manageProjects(): void
    {
        $this->closeProjectForm();
        $this->setPanel('projects');
    }

    public function newProject(): void
    {
        $this->reset(['name', 'repositoryUrl', 'websiteUrl', 'targetMode', 'baseBranch', 'deployedSha', 'repairPolicy', 'notice', 'connection']);
        $this->editingProjectId = null;
        $this->resetValidation();
        $this->panel = 'projects';
        $this->showingProjectForm = true;
    }

    public function closeProjectForm(): void
    {
        $this->showingProjectForm = false;
        $this->editingProjectId = null;
        $this->resetValidation();
    }

    public function editProject(int $id): void
    {
        $project = $this->projects()->findOrFail($id);
        $this->panel = 'projects';
        if ($project->runs()->whereNotIn('status', self::TERMINAL_STATUSES)->exists()) {
            $this->addError('run', __('messages.edit_active'));

            return;
        }
        $this->editingProjectId = $project->id;
        $this->name = $project->name;
        $this->repositoryUrl = $project->repository_url ?? '';
        $this->websiteUrl = $project->website_url;
        $this->targetMode = $project->target_mode;
        $this->baseBranch = $project->base_branch ?? '';
        $this->deployedSha = $project->deployed_sha ?? '';
        $this->repairPolicy = $project->repair_policy === 'report_only' ? 'verified_pr' : $project->repair_policy;
        $this->showingProjectForm = true;
        $this->notice = null;
        $this->resetValidation();
    }

    public function saveProject(TargetPolicy $targets): void
    {
        $this->repositoryUrl = trim($this->repositoryUrl);
        $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'repositoryUrl' => ['nullable', 'url:https', 'max:500', 'regex:~^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?/?$~'],
            'websiteUrl' => ['required', 'url:http,https', 'max:2000'],
            'targetMode' => ['required', Rule::in(['public', 'local'])],
            'baseBranch' => ['nullable', 'string', 'max:200', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~'],
            'deployedSha' => ['nullable', 'regex:/^[a-fA-F0-9]{40}$/'],
            'repairPolicy' => ['required', Rule::in(['suggest_only', 'verified_pr'])],
        ], [
            'repositoryUrl.regex' => __('messages.repository_url'),
            'deployedSha.regex' => __('messages.deployed_sha'),
        ], [
            'name' => __('messages.attributes.name'),
            'repositoryUrl' => __('messages.attributes.repositoryUrl'),
            'websiteUrl' => __('messages.attributes.websiteUrl'),
            'targetMode' => __('messages.attributes.targetMode'),
            'baseBranch' => __('messages.attributes.baseBranch'),
            'deployedSha' => __('messages.attributes.deployedSha'),
            'repairPolicy' => __('messages.attributes.repairPolicy'),
        ]);

        try {
            $targets->assertAllowed($this->websiteUrl, $this->targetMode);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['websiteUrl' => $exception->getMessage()]);
        }

        $attributes = [
            'user_id' => auth()->id(),
            'name' => trim($this->name),
            'repository_url' => $this->repositoryUrl !== '' ? rtrim($this->repositoryUrl, '/') : null,
            'website_url' => $this->websiteUrl,
            'target_mode' => $this->targetMode,
            'base_branch' => $this->repositoryUrl !== '' ? ($this->baseBranch ?: null) : null,
            'deployed_sha' => $this->repositoryUrl !== '' && $this->deployedSha ? strtolower($this->deployedSha) : null,
            'repair_policy' => $this->repositoryUrl !== '' ? $this->repairPolicy : 'report_only',
        ];

        if ($this->editingProjectId) {
            $project = DB::transaction(function () use ($attributes): Project {
                $project = $this->projects()->whereKey($this->editingProjectId)->lockForUpdate()->firstOrFail();
                if ($project->runs()->whereNotIn('status', self::TERMINAL_STATUSES)->exists()) {
                    throw ValidationException::withMessages([
                        'name' => __('messages.change_active'),
                    ]);
                }
                $project->update($attributes);

                return $project;
            });
        } else {
            $project = Project::query()->create([
                ...$attributes,
                'goal' => QaRun::AUTOMATIC_GOAL,
                'expected_behavior' => QaRun::AUTOMATIC_EXPECTED_BEHAVIOR,
            ]);
        }

        $this->selectProject($project->id);
        $this->panel = 'projects';
        $this->notice = $project->repository_url ? __('messages.project_saved') : __('messages.website_project_saved');
    }

    public function selectProject(int $id): void
    {
        $project = $this->projects()->findOrFail($id);
        $this->selectedProjectId = $project->id;
        $this->selectedRunId = $project->runs()->latest('id')->value('id');
        $this->showingProjectForm = false;
        $this->editingProjectId = null;
        $this->connection = null;
        $this->historicalRun = false;
        $this->historyPage = 1;
        $this->runRequestId = (string) Str::uuid();
        $this->notice = null;
        $this->panel = 'workspace';
        $this->restoreRunSetup($project);
        $this->reset(['allowTestWrites', 'findingSector', 'findingSeverity']);
        $this->resetValidation();
    }

    public function selectRun(int $id): void
    {
        $run = $this->selectedProject()->runs()->findOrFail($id);
        $this->selectedRunId = $run->id;
        $this->historicalRun = true;
        $this->reset(['findingSector', 'findingSeverity']);
    }

    public function checkConnection(GitHubAppClient $github, TargetPolicy $targets): void
    {
        $project = $this->selectedProject();
        $this->connection = null;

        try {
            $targets->assertAllowed($project->website_url, $project->target_mode);
            if (blank($project->repository_url)) {
                $this->connection = [
                    'ok' => true,
                    'can_push' => false,
                    'message' => __('messages.website_connection_ready'),
                ];

                return;
            }
            $access = app(RepositoryAccess::class);
            $access->assertAllowed($project->user, $project->repository_url);
            $repository = $github->inspectRepository($project->repository_url);
            $branch = $project->base_branch ?: $repository['default_branch'];
            $canPush = $repository['can_push'] && $access->canWrite($project->user, $project->repository_url);
            $this->connection = [
                'ok' => true,
                'repository' => $repository['full_name'],
                'can_push' => $canPush,
                'branch' => $branch,
                'head_sha' => $branch === $repository['default_branch'] ? $repository['head_sha'] : $github->branchHead($project->repository_url, $branch),
                'message' => $canPush
                    ? __('messages.connection_ready')
                    : __('messages.connection_readonly'),
            ];
        } catch (AuthorizationException $exception) {
            $this->connection = [
                'ok' => false,
                'can_push' => false,
                'needs_repository_grant' => true,
                'message' => $exception->getMessage(),
            ];
        } catch (\Throwable $exception) {
            report($exception);
            $this->connection = [
                'ok' => false,
                'can_push' => false,
                'message' => __('messages.connection_failed'),
            ];
        }
    }

    private function restoreRunSetup(Project $project): void
    {
        $saved = $project->run_preferences ?? [];
        $this->runPreferencesVersion = $project->run_preferences_version;
        $this->runMode = $saved['mode'] ?? QaRun::CHECKS_ONLY;
        $this->publicationMode = $saved['publication'] ?? 'draft';
        $this->reviewDepth = $saved['depth'] ?? 'extended';
        $this->runGuidance = GuidedRunInput::guidance($saved['guidance'] ?? null);
        $this->runSectors = QaSectors::selected($project->qa_sectors ?? QaRuleCatalog::SECTORS);
        $this->focusRuleIds = $saved['rules'] ?? [];
    }

    private function runSetup(): array
    {
        return [
            'mode' => $this->runMode,
            'publication' => $this->publicationMode,
            'depth' => $this->reviewDepth,
            'guidance' => $this->runGuidance,
            'rules' => $this->focusRuleIds,
            'focus' => QaSectors::selected($this->runSectors),
        ];
    }

    public function saveRunSetup(#[SensitiveParameter] array $credentialValues = []): void
    {
        $project = $this->selectedProject();
        $this->runGuidance = GuidedRunInput::redact(GuidedRunInput::guidance($this->runGuidance),
            [...GuidedRunInput::secrets($project->website_test_account ?? []),
                ...array_values(array_filter(array_slice($credentialValues, 0, 8), fn ($value): bool => is_string($value) && $value !== '' && strlen($value) <= 2048))]);
        $this->validate([
            'runMode' => ['required', Rule::in([QaRun::CHECKS_ONLY, QaRun::CHECK_AND_FIX])],
            'publicationMode' => ['required', Rule::in(QaRun::PUBLICATION_MODES)],
            'reviewDepth' => ['required', Rule::in(QaRun::REVIEW_DEPTHS)],
            'runGuidance' => ['nullable', 'string', 'max:1000'],
            'runSectors' => ['required', 'array', 'list', 'min:1', 'max:'.count(QaRuleCatalog::SECTORS)],
            'runSectors.*' => ['string', 'distinct', Rule::in(QaRuleCatalog::SECTORS)],
        ]);
        if ($this->persistRunSetup($project)) {
            $this->resetErrorBag('runSetup');
            $this->dispatch('run-setup-saved');
        }
    }

    public function importRunSetup(array $legacy): void
    {
        if ($this->runPreferencesVersion !== 0 || $legacy === []) {
            return;
        }
        foreach (['runMode' => [QaRun::CHECKS_ONLY, QaRun::CHECK_AND_FIX], 'publicationMode' => QaRun::PUBLICATION_MODES, 'reviewDepth' => QaRun::REVIEW_DEPTHS] as $key => $choices) {
            if (in_array($legacy[$key] ?? null, $choices, true)) {
                $this->{$key} = $legacy[$key];
            }
        }
        $this->saveRunSetup();
    }

    public function resetRunSetup(): void
    {
        $this->reset(['runMode', 'publicationMode', 'reviewDepth', 'runGuidance', 'allowTestWrites', 'runSectors', 'focusRuleIds']);
        $this->saveRunSetup();
    }

    private function persistRunSetup(Project $project): bool
    {
        $settings = $this->runSetup();
        try {
            $updated = $this->projects()->whereKey($project->id)
                ->where('run_preferences_version', $this->runPreferencesVersion)->update([
                    'run_preferences' => json_encode(array_diff_key($settings, ['focus' => true]), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'qa_sectors' => json_encode($settings['focus'], JSON_THROW_ON_ERROR),
                    'run_preferences_version' => DB::raw('run_preferences_version + 1'),
                ]);
        } catch (QueryException) {
            RunDiagnostics::workspace('settings_persistence_failed', $project);
            $this->addError('runSetup', __('qa-workflow.setup_save_failed'));

            return false;
        }
        if ($updated === 0) {
            RunDiagnostics::workspace('settings_conflict', $project);
            $this->restoreRunSetup($project->refresh());
            $this->addError('runSetup', __('qa-workflow.setup_changed_elsewhere'));

            return false;
        }

        $this->runPreferencesVersion++;

        return true;
    }

    public function refreshRunStatus(): void
    {
        $project = $this->selectedProject();
        $version = $this->runStatusVersion($project);
        if ($version === $this->runStatusVersion) {
            $this->skipRender();
        }
    }

    private function runStatusVersion(Project $project): string
    {
        $latest = $project->runs()->first(['id', 'status', 'updated_at']);
        $selected = $this->historicalRun && $this->selectedRunId
            ? $project->runs()->find($this->selectedRunId, ['id', 'status', 'updated_at']) : $latest;
        $lastStep = $selected?->steps()->reorder()->max('id');

        return hash('sha256', serialize([$latest?->getAttributes(), $selected?->getAttributes(), $lastStep]));
    }

    public function changeHistoryPage(int $page): void
    {
        $this->historyPage = max(1, min(5000, $page));
    }

    private function ruleBrowseKey(): string
    {
        return 'trace.rules.'.$this->operatorId.'.'.$this->selectedProjectId;
    }

    private function restoreRuleBrowseState(): void
    {
        $stored = Cache::get($this->ruleBrowseKey(), []);
        $query = request()->query();
        $filter = fn (string $name, string $key, string $default): string => is_string($query[$name] ?? null)
            ? $query[$name]
            : ($stored[$key] ?? $default);
        $this->ruleSearch = mb_substr($filter('q', 'search', ''), 0, 100);
        $this->ruleSector = $filter('sector', 'sector', 'all');
        $this->ruleSeverity = $filter('severity', 'severity', 'all');
        $this->ruleExecution = $filter('execution', 'execution', 'all');
        $page = $query['rule-page'] ?? $stored['page'] ?? 1;
        $this->rulePage = max(1, min(500, is_numeric($page) ? (int) $page : 1));
    }

    private function rememberRuleBrowseState(): void
    {
        if ($this->panel !== 'rules' || $this->selectedProjectId === null) {
            return;
        }
        Cache::put($this->ruleBrowseKey(), [
            'search' => mb_substr($this->ruleSearch, 0, 100), 'sector' => $this->ruleSector,
            'severity' => $this->ruleSeverity, 'execution' => $this->ruleExecution, 'page' => $this->rulePage,
        ], now()->addDays(30));
    }

    public function saveWebsiteTestAccount(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password, #[SensitiveParameter] array $fields, bool $editSaved = false, bool $removePassword = false): bool
    {
        DB::transaction(function () use ($email, $password, $fields, $editSaved, $removePassword): void {
            $project = $this->projects()->lockForUpdate()->findOrFail($this->selectedProjectId);
            $saved = $editSaved ? ($project->website_test_account ?? []) : [];
            $account = GuidedRunInput::testAccount($email, $password, $fields, $saved, $removePassword);
            if ($account === null) {
                throw ValidationException::withMessages(['testEmail' => __('qa-workflow.test_account_empty')]);
            }
            $this->runGuidance = GuidedRunInput::guidance($this->runGuidance, $account);
            $project->forceFill(['website_test_account' => $account])->save();
        });
        $this->resetValidation(['testEmail', 'testPassword', 'testFields', 'testFields.*', 'allowTestWrites']);
        $this->dispatch('website-test-account-saved');

        return true;
    }

    public function removeWebsiteTestAccount(): bool
    {
        $this->selectedProject()->forceFill(['website_test_account' => null])->save();
        $this->allowTestWrites = false;
        $this->resetValidation(['testEmail', 'testPassword', 'testFields', 'testFields.*', 'allowTestWrites']);

        return true;
    }

    public function startRun(QaRuleCatalog $catalog, #[SensitiveParameter] string $testEmail = '', #[SensitiveParameter] string $testPassword = '', #[SensitiveParameter] array $testFields = [], bool $useSavedAccount = false): void
    {
        $project = $this->selectedProject();
        if ($duplicate = $project->runs()->where('request_id', $this->runRequestId)->first()) {
            RunDiagnostics::event($duplicate, 'requested', 'duplicate_suppressed');

            return;
        }
        $this->runGuidance = GuidedRunInput::guidance($this->runGuidance);
        $validated = $this->validate([
            'runGuidance' => ['nullable', 'string', 'max:1000'],
            'runMode' => ['required', Rule::in([QaRun::CHECKS_ONLY, QaRun::CHECK_AND_FIX])],
            'publicationMode' => ['required', Rule::in(QaRun::PUBLICATION_MODES)],
            'reviewDepth' => ['required', Rule::in(QaRun::REVIEW_DEPTHS)],
            'allowTestWrites' => ['boolean'],
            'runSectors' => ['present', 'array', 'list', 'max:'.count(QaRuleCatalog::SECTORS)],
            'runSectors.*' => ['string', 'distinct', Rule::in(QaRuleCatalog::SECTORS)],
        ], [], [
            'runGuidance' => __('ui.run_guidance'),
            'runSectors' => __('qa-sectors.title'),
            'runSectors.*' => __('qa-sectors.title'),
        ]);
        $credentials = $useSavedAccount
            ? $project->website_test_account
            : GuidedRunInput::testAccount($testEmail, $testPassword, $testFields);
        if ($useSavedAccount && $credentials === null) {
            throw ValidationException::withMessages(['testEmail' => __('qa-workflow.test_account_changed')]);
        }
        if (isset($credentials['fields'])) {
            $credentials['fields'] = array_map(fn (array $field): array => ['label' => $field['label'], 'value' => $field['value']], $credentials['fields']);
        }
        $guidance = $this->runGuidance = GuidedRunInput::redact(GuidedRunInput::guidance($validated['runGuidance'] ?? null, $credentials),
            GuidedRunInput::secrets($project->website_test_account ?? []));
        $allowWrites = $validated['allowTestWrites'];
        if ($allowWrites && $credentials === null) {
            throw ValidationException::withMessages(['allowTestWrites' => __('qa-workflow.test_writes_need_account')]);
        }
        $depth = $validated['reviewDepth'];
        $sectors = QaSectors::selected($validated['runSectors']);
        if ($credentials !== null && array_intersect(GuidedRunInput::BROWSER_SECTORS, $sectors) === []) {
            throw ValidationException::withMessages(['testEmail' => __('qa-workflow.test_account_needs_browser')]);
        }
        $mode = $validated['runMode'];
        $publicationMode = $mode === QaRun::CHECK_AND_FIX && $project->repair_policy === 'verified_pr' ? $validated['publicationMode'] : null;

        if ($issue = $this->runConfigurationIssue($project, $sectors, $mode)) {
            $this->addError('run', $issue);

            return;
        }

        if ($mode === QaRun::CHECK_AND_FIX) {
            $grant = app(RepositoryAccess::class)->workspaceGrants(auth()->user(), $project->repository_url, refresh: true);
            if (! $grant['read']) {
                throw ValidationException::withMessages(['run' => __('repository-access.denied')]);
            }
            if ($publicationMode !== null && ! $grant['write']) {
                $publicationMode = 'review_first';
            }
        }
        $pinned = array_filter(array_map($catalog->find(...), $this->focusRuleIds),
            fn (?array $rule): bool => $rule !== null && in_array($rule['sector'], $sectors, true));
        $guide = array_values(array_column([...$catalog->recommend($sectors, $guidance, $depth === 'extended' ? 24 : 8), ...$pinned], null, 'id'));
        $run = DB::transaction(function () use ($project, $guidance, $sectors, $guide, $mode, $publicationMode, $credentials, $allowWrites, $depth, $useSavedAccount): ?QaRun {
            $requestedProject = $project;
            $project = $this->projects()->whereKey($requestedProject->id)->lockForUpdate()->firstOrFail();
            if ($useSavedAccount && $project->getRawOriginal('website_test_account') !== $requestedProject->getRawOriginal('website_test_account')) {
                throw ValidationException::withMessages(['testEmail' => __('qa-workflow.test_account_changed')]);
            }
            if ($mode === QaRun::CHECK_AND_FIX && ($project->repository_url !== $requestedProject->repository_url || $project->repair_policy !== $requestedProject->repair_policy)) {
                throw ValidationException::withMessages(['run' => __('qa-workflow.setup_changed_elsewhere')]);
            }
            if ($issue = $this->runConfigurationIssue($project, $sectors, $mode)) {
                throw ValidationException::withMessages(['run' => $issue]);
            }
            if ($duplicate = $project->runs()->where('request_id', $this->runRequestId)->first()) {
                RunDiagnostics::event($duplicate, 'requested', 'duplicate_suppressed');

                return null;
            }
            if ($active = $project->runs()->whereNotIn('status', self::TERMINAL_STATUSES)->first()) {
                RunDiagnostics::event($active, 'requested', 'already_active');
                throw ValidationException::withMessages(['run' => __('messages.run_active')]);
            }
            if ([...($project->run_preferences ?? []), 'focus' => $project->qa_sectors] !== $this->runSetup() && ! $this->persistRunSetup($project)) {
                return null;
            }

            $run = $project->runs()->create([
                'status' => 'queued',
                'request_id' => $this->runRequestId,
                'automatic' => true,
                'advanced' => true,
                'guidance' => $guidance === '' ? null : $guidance,
                'goal' => QaRun::ADVANCED_GOAL,
                'expected_behavior' => QaRun::AUTOMATIC_EXPECTED_BEHAVIOR,
                'base_sha' => $project->deployed_sha,
                'qa_sectors' => $sectors,
                'run_mode' => $mode,
                'publication_mode' => $publicationMode,
                'target_credentials' => $credentials,
                'allow_test_writes' => $allowWrites,
                'review_depth' => $depth,
                'report' => ['rule_guide' => $guide, 'setup' => [...$this->runSetup(), 'publication' => $publicationMode], 'rule_results' => app(RuleExecution::class)->snapshot($sectors, $guide)],
            ]);
            RunDiagnostics::event($run, 'requested', 'queued');
            if (config('queue.default') === 'database'
                && config('queue.connections.database.connection') === null
                && ! config('queue.connections.database.after_commit')) {
                ExecuteQaRun::dispatch($run->id);
            } else {
                ExecuteQaRun::dispatch($run->id)->afterCommit();
            }

            return $run;
        });

        if ($run === null) {
            return;
        }
        $this->allowTestWrites = false;
        $this->runRequestId = (string) Str::uuid();
        if (! $this->historicalRun) {
            $this->selectedRunId = $run->id;
            $this->historyPage = 1;
            $this->reset(['findingSector', 'findingSeverity']);
        }
        $this->panel = 'workspace';
        $this->dispatch('qa-run-queued', url: $this->historicalRun ? null : route('projects.workspace', [$project, 'runs', $run->publicReference()]));
        $this->notice = __('messages.run_queued');
        $this->resetValidation('run');
    }

    public function saveRuleSelection(): void
    {
        $project = $this->selectedProject();
        $validated = $this->validate([
            'runSectors' => ['required', 'array', 'list', 'min:1', 'max:'.count(QaRuleCatalog::SECTORS)],
            'runSectors.*' => ['string', 'distinct', Rule::in(QaRuleCatalog::SECTORS)],
        ], ['runSectors.required' => __('qa-sectors.select_one')], ['runSectors' => __('qa-sectors.title')]);
        $this->runSectors = QaSectors::selected($validated['runSectors']);
        if ($this->persistRunSetup($project)) {
            $this->notice = __('qa-workflow.focus_saved');
        }
    }

    public function reviewedRepair(int $id, bool $autoMerge): void
    {
        app(RepairPublication::class)->queue(auth()->user(), $this->selectedProjectId, $id, $autoMerge);
        $this->notice = __('qa-workflow.publication_queued');
    }

    public function generateRunGuidance(QaRuleCatalog $catalog): void
    {
        $project = $this->selectedProject();
        if (filled(trim($this->runGuidance))) {
            return;
        }

        $sectors = QaSectors::selected($this->runSectors);
        if ($sectors === []) {
            $this->addError('runSectors', __('qa-sectors.select_one'));

            return;
        }

        $ruleExamples = collect($catalog->recommend($sectors, null, 4))
            ->map(fn (array $rule): string => '• '.$rule['id'].' '.Str::limit(Str::squish($rule['check']), 115))
            ->implode("\n");
        $this->runGuidance = implode("\n\n", array_filter([
            __('workspace.guidance_intro'),
            $ruleExamples,
            __($project->repository_url ? 'workspace.guidance_code' : 'workspace.guidance_site'),
        ]));
        $this->resetValidation(['runGuidance', 'runSectors']);
        $this->saveRunSetup();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['ruleSearch', 'ruleSector', 'ruleSeverity', 'ruleExecution'], true)) {
            $this->rulePage = 1;
            $this->rememberRuleBrowseState();
        } elseif ($property === 'rulePage') {
            $this->rememberRuleBrowseState();
        }
    }

    public function changeRulePage(int $page): void
    {
        $this->rulePage = max(1, min(500, $page));
        $this->rememberRuleBrowseState();
    }

    public function useRuleForGuidance(string $ruleId, QaRuleCatalog $catalog): void
    {
        $this->selectedProject();
        $rule = $catalog->find($ruleId);
        abort_unless($rule !== null, 404);

        $this->setPanel('workspace');
        if ($this->appendGuidance($rule['id'].' '.Str::squish($rule['check']))) {
            $this->runSectors = QaSectors::selected([...$this->runSectors, $rule['sector']]);
            $this->focusRuleIds = array_slice(array_values(array_unique([...$this->focusRuleIds, $rule['id']])), -24);
            $this->saveRunSetup();
        }
    }

    public function useFindingForGuidance(int $findingId): void
    {
        $run = $this->selectedProject()->runs()->findOrFail($this->selectedRunId);
        $finding = $run->findings()->findOrFail($findingId);
        $sector = $finding->evidence['sector'] ?? null;
        abort_unless(in_array($sector, QaSectors::ALL, true), 404);

        $line = __('qa-sectors.guidance_finding', [
            'sector' => __('qa-sectors.names.'.$sector),
            'title' => Str::limit($finding->title, 160),
        ]);
        $path = $finding->evidence['path'] ?? null;
        if (is_string($path) && preg_match('~\A(?:[a-zA-Z0-9_.-]+/)*[a-zA-Z0-9_.-]+\z~D', $path)) {
            $line .= ' '.__('qa-sectors.guidance_path', ['path' => Str::limit($path, 140)]);
        }
        $remediation = $finding->evidence['remediation'] ?? null;
        if (is_string($remediation)) {
            $line .= ' '.Str::limit(Str::squish($remediation), 260);
        }
        if ($this->appendGuidance($line)) {
            $this->saveRunSetup();
        }
    }

    private function appendGuidance(string $line): bool
    {
        $existing = trim($this->runGuidance);
        if (str_contains($existing, $line)) {
            $this->dispatch('qa-guidance-filled');

            return true;
        }

        $draft = $existing === '' ? $line : $existing."\n\n".$line;
        if (mb_strlen($draft) > 1000) {
            $this->addError('runGuidance', __('qa-sectors.guidance_full'));
            $this->dispatch('qa-guidance-filled');

            return false;
        }
        $this->runGuidance = $draft;
        $this->resetValidation('runGuidance');
        $this->dispatch('qa-guidance-filled');

        return true;
    }

    public function cancelRun(int $id): void
    {
        $run = $this->selectedProject()->runs()->findOrFail($id);
        DB::transaction(function () use ($run) {
            $run = QaRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === 'publishing') {
                throw ValidationException::withMessages(['run' => __('qa-workflow.publication_in_progress')]);
            }
            if (! in_array($run->status, self::TERMINAL_STATUSES, true)) {
                $run->update(['status' => 'cancelled', 'target_credentials' => null, 'finished_at' => now()]);
            }
        });
        RunDiagnostics::event($run, 'cancel', 'requested');
        $this->notice = __('messages.cancelled');
    }

    private function projects(): Builder
    {
        return Project::query()->where('user_id', auth()->id())->latest('id');
    }

    private function selectedProject(): Project
    {
        return $this->projects()->findOrFail($this->selectedProjectId);
    }

    private function canFixProject(Project $project): bool
    {
        return app(RepairPublication::class)->canFixProject($project);
    }

    private function canPublishRun(Project $project, QaRun $run, bool $refresh = false): bool
    {
        return app(RepairPublication::class)->canPublish(auth()->user(), $project, $run, $refresh);
    }

    private function runConfigurationIssue(Project $project, array $sectors, string $mode): ?string
    {
        return match (true) {
            $sectors === [] => __('qa-sectors.select_one'),
            $mode === QaRun::CHECK_AND_FIX && ! $this->canFixProject($project) => __('qa-workflow.repair_requires_project'),
            $mode === QaRun::CHECK_AND_FIX && array_intersect($sectors, ['ui', 'ux', 'backend']) === [] => __('qa-workflow.repair_requires_focus'),
            $mode === QaRun::CHECK_AND_FIX && ! app(ModelClient::class)->forUser(auth()->user())->ready() => __('qa-workflow.repair_reasons.model_unavailable'),
            $mode === QaRun::CHECK_AND_FIX && ! app(RepositoryAccess::class)->workspaceGrants(auth()->user(), $project->repository_url)['read'] => __('repository-access.denied'),
            ! QaSectors::needsBrowser($sectors) && QaSectors::needsRepository($sectors) && ! $project->repository_url => __('qa-workflow.focus_requires_repository'),
            QaSectors::needsBrowser($sectors) && ! app(BrowserWorker::class)->ready() => __('ui.configure_browser_hint'),
            default => null,
        };
    }

    private function runPullNumber(?QaRun $run, ?Project $project): ?int
    {
        if (! $run?->pr_url || ! $project?->repository_url) {
            return null;
        }

        try {
            $repository = RepositoryUrl::parse($project->repository_url)['full_name'];
        } catch (InvalidArgumentException) {
            return null;
        }

        return preg_match('~\Ahttps://github\.com/'.preg_quote($repository, '~').'/pull/([1-9][0-9]*)\z~i', $run->pr_url, $matches)
            ? (int) $matches[1]
            : null;
    }

    public function render(): View
    {
        $projects = $this->projects()->get();
        $project = $this->selectedProjectId ? $this->selectedProject() : null;
        $showRuns = $this->panel === 'workspace';
        $runs = $showRuns && $project
            ? $project->runs()->forPage(max(1, $this->historyPage), 20)->limit(21)
                ->get(['id', 'number', 'created_at', 'advanced', 'guidance', 'status'])
            : collect();
        $hasMoreRuns = $runs->count() > 20;
        $runs = $runs->take(20);
        $pollRuns = $showRuns && $project && $project->runs()->whereNotIn('status', self::TERMINAL_STATUSES)->exists();
        $this->runStatusVersion = $showRuns && $project ? $this->runStatusVersion($project) : null;
        if ($pollRuns && ! $this->historicalRun) {
            $this->selectedRunId = $project->runs()->value('id');
        }
        $run = $showRuns && $this->selectedRunId && $project
            ? $project->runs()->with(['steps', 'findings'])->findOrFail($this->selectedRunId)
            : null;

        $githubCallbackUrl = $this->panel === 'settings' ? GitHubAccount::callbackUrl() : null;
        $runConfigurationIssue = $project ? $this->runConfigurationIssue($project, QaSectors::selected($this->runSectors), $this->runMode) : null;

        $catalogs = [];
        if ($this->panel === 'rules') {
            $catalog = app(QaRuleCatalog::class);
            $sector = in_array($this->ruleSector, QaRuleCatalog::SECTORS, true) ? [$this->ruleSector] : null;
            $search = Str::limit(trim($this->ruleSearch), 120, '');
            $ruleIds = match ($this->ruleExecution) {
                'executable' => array_keys(RuleExecution::CHECKS),
                'guidance' => array_keys(RuleExecution::CHECKS),
                default => null,
            };
            $excludeIds = $this->ruleExecution === 'guidance';
            $severity = in_array($this->ruleSeverity, ['low', 'medium', 'high', 'critical'], true) ? $this->ruleSeverity : null;
            $total = $catalog->count($sector, $search, $severity, $ruleIds, $excludeIds);
            $pages = max(1, (int) ceil($total / self::RULES_PER_PAGE));
            $page = max(1, min($this->rulePage, $pages));
            $catalogs = [
                'ruleEntries' => $catalog->search($sector, $search, self::RULES_PER_PAGE, ($page - 1) * self::RULES_PER_PAGE, $severity, $ruleIds, $excludeIds),
                'ruleTotal' => $total,
                'ruleTotalPages' => $pages,
                'ruleCurrentPage' => $page,
                'ruleCatalogTotal' => $catalog->count(),
                'ruleCategories' => $catalog->categories(),
                'ruleSourceReady' => $project?->repository_url
                    && app(RepositoryAccess::class)->workspaceGrants(auth()->user(), $project->repository_url)['read'],
            ];
        }

        return view('livewire.dashboard', [
            'projects' => $projects,
            'project' => $project,
            'runs' => $runs,
            'hasMoreRuns' => $hasMoreRuns,
            'pollRuns' => $pollRuns,
            'run' => $run,
            'runPullNumber' => $this->runPullNumber($run, $project),
            'canPublishRun' => $project && $run && $this->canPublishRun($project, $run),
            'repositorySections' => RepositoryWorkspace::SECTIONS,
            'githubReady' => $this->panel === 'settings' && GitHubAppClient::hasSigningKey(),
            'githubOAuthReady' => $githubCallbackUrl !== null && GitHubAccount::hasOAuthCredentials(),
            'githubCallbackUrl' => $githubCallbackUrl,
            'modelReady' => app(ModelClient::class)->forUser(auth()->user())->ready(),
            'browserReady' => app(BrowserWorker::class)->ready(),
            'canStartRun' => $runConfigurationIssue === null,
            'canFixProject' => $project && $this->canFixProject($project),
            'needsPublicationGrant' => $project?->repository_url && $this->runMode === QaRun::CHECK_AND_FIX
                && $project->repair_policy === 'verified_pr'
                && ! app(RepositoryAccess::class)->workspaceGrants(auth()->user(), $project->repository_url)['write'],
            'runConfigurationIssue' => $runConfigurationIssue,
            'websiteTestAccount' => $showRuns ? GuidedRunInput::accountForForm($project?->website_test_account) : null,
            'availableQaSectors' => QaSectors::ALL,
            'runFocusGroups' => ['checks' => QaSectors::ALL, 'reference' => array_values(array_diff(QaRuleCatalog::SECTORS, QaSectors::ALL))],
            'terminalStatuses' => self::TERMINAL_STATUSES,
            'installationUrl' => GitHubAppClient::installationUrl(),
            ...$catalogs,
        ])->layout('layouts.app');
    }
}
