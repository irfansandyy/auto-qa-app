<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class QaRuleCatalog
{
    public const SECTORS = [
        'security', 'ui', 'ux', 'performance', 'backend', 'database', 'readability', 'reliability',
        'maintainability', 'api', 'compatibility', 'testing', 'observability', 'privacy', 'delivery',
        'accessibility', 'architecture', 'concurrency', 'localization', 'configuration', 'dependencies',
        'data_integrity', 'operability', 'documentation',
    ];

    private const SEVERITY_WEIGHT = ['high' => 3, 'medium' => 2, 'low' => 1];

    private const FOCUS_FILLER = ['check', 'review', 'test', 'please', 'the', 'when', 'with', 'from', 'that', 'this', 'periksa', 'tolong', 'yang', 'dan', 'untuk', 'dengan', 'pada', 'uji'];

    /** @return array<string, array{label: string, count: int}> */
    public function categories(): array
    {
        $counts = DB::table('qa_rules')->selectRaw('sector, count(*) as total')->groupBy('sector')->pluck('total', 'sector');
        $categories = [];
        foreach (self::SECTORS as $sector) {
            $categories[$sector] = [
                'label' => __('qa-rule-catalog.'.$sector),
                'count' => (int) $counts->get($sector, 0),
            ];
        }

        return $categories;
    }

    /**
     * @param  list<string>|null  $sectors
     * @return list<array{id: string, sector: string, title: string, check: string, remediation: string, scope: string, severity: string, mode: string}>
     */
    public function search(?array $sectors = null, ?string $query = null, int $limit = 24, int $offset = 0, ?string $severity = null, ?array $ids = null, bool $excludeIds = false): array
    {
        return $this->query($sectors, $query, $severity, $ids, $excludeIds)->orderBy('sector')->orderBy('id')
            ->offset(max(0, $offset))->limit(max(1, min($limit, 100)))->get()
            ->map(static fn (object $rule): array => (array) $rule)->all();
    }

    /** @param list<string>|null $sectors */
    public function count(?array $sectors = null, ?string $query = null, ?string $severity = null, ?array $ids = null, bool $excludeIds = false): int
    {
        return $this->query($sectors, $query, $severity, $ids, $excludeIds)->count();
    }

    /** @return array{id: string, sector: string, title: string, check: string, remediation: string, scope: string, severity: string, mode: string}|null */
    public function find(string $id): ?array
    {
        $rule = DB::table('qa_rules')->where('id', mb_strtolower(trim($id)))->first();

        return $rule === null ? null : (array) $rule;
    }

    /**
     * @param  list<string>  $sectors
     * @return list<array{id: string, sector: string, title: string, check: string, remediation: string, scope: string, severity: string, mode: string}>
     */
    public function recommend(array $sectors, ?string $focus = null, int $limit = 8): array
    {
        $sectors = array_values(array_intersect(self::SECTORS, $sectors));
        $limit = max(1, min($limit, 24));
        if ($sectors === []) {
            return [];
        }

        $terms = array_diff($this->terms($focus), self::FOCUS_FILLER);
        $groups = $terms === [] ? $this->defaultGroups($sectors, $limit) : $this->guidedGroups($sectors, $terms);

        $best = collect($sectors)->filter(static fn (string $sector): bool => isset($groups[$sector]))
            ->sortByDesc(static fn (string $sector): int => $groups[$sector][0]['relevance'])->values()->all();
        $recommendations = [];
        for ($round = 0; $round < $limit; $round++) {
            foreach ($best as $sector) {
                if (isset($groups[$sector][$round])) {
                    $recommendations[] = $groups[$sector][$round]['rule'];
                }
                if (count($recommendations) === $limit) {
                    return $recommendations;
                }
            }
        }

        return $recommendations;
    }

    /**
     * @param  list<string>  $sectors
     * @return array<string, list<array{rule: array, relevance: int}>>
     */
    private function defaultGroups(array $sectors, int $limit): array
    {
        $ranked = $this->query($sectors, null)->select('*')->selectRaw(
            "row_number() over (partition by sector order by case mode when 'automated' then 0 else 1 end,
             case severity when 'high' then 0 when 'medium' then 1 else 2 end, id) as rule_order",
        );
        $rules = DB::query()->fromSub($ranked, 'ranked_rules')->where('rule_order', '<=', $limit)->orderBy('rule_order')
            ->get(['id', 'sector', 'title', 'check', 'remediation', 'scope', 'severity', 'mode']);

        return $rules->groupBy('sector')->map(static fn ($sectorRules): array => $sectorRules
            ->map(static fn (object $rule): array => ['rule' => (array) $rule, 'relevance' => 0])->all())->all();
    }

    /**
     * @param  list<string>  $sectors
     * @param  list<string>  $terms
     * @return array<string, list<array{rule: array, relevance: int, weight: int}>>
     */
    private function guidedGroups(array $sectors, array $terms): array
    {
        return $this->query($sectors, null)->orderBy('id')->get()->groupBy('sector')
            ->map(static function ($rules) use ($terms): array {
                return $rules->map(static function (object $rule) use ($terms): array {
                    $title = mb_strtolower($rule->title.' '.$rule->id);
                    $description = mb_strtolower($rule->check.' '.$rule->remediation);
                    $relevance = 0;
                    foreach ($terms as $term) {
                        $relevance += str_contains($title, $term) ? 3 : (int) str_contains($description, $term);
                    }

                    return ['rule' => (array) $rule, 'relevance' => $relevance, 'weight' => self::SEVERITY_WEIGHT[$rule->severity]];
                })->sortBy([['relevance', 'desc'], ['weight', 'desc'], ['rule.id', 'asc']])->values()->all();
            })->all();
    }

    /** @param list<string>|null $sectors */
    private function query(?array $sectors, ?string $query, ?string $severity = null, ?array $ids = null, bool $excludeIds = false): Builder
    {
        $builder = DB::table('qa_rules');
        if ($sectors !== null) {
            $builder->whereIn('sector', array_values(array_intersect(self::SECTORS, $sectors)));
        }

        if ($severity !== null) {
            $builder->where('severity', $severity);
        }
        if ($ids !== null) {
            $builder->whereIn('id', $ids, not: $excludeIds);
        }

        $terms = $this->terms($query);
        if ($terms === [] && is_string($query) && trim($query) !== '') {
            return $builder->whereRaw('1 = 0');
        }

        foreach ($terms as $term) {
            $pattern = '%'.$term.'%';
            $builder->where(static function (Builder $builder) use ($pattern): void {
                $builder->whereLike('id', $pattern)->orWhereLike('title', $pattern)
                    ->orWhereLike('check', $pattern)->orWhereLike('remediation', $pattern);
            });
        }

        return $builder;
    }

    /** @return list<string> */
    private function terms(?string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower(mb_substr($query ?? '', 0, 240)), $matches);

        return array_slice(array_values(array_unique($matches[0] ?? [])), 0, 10);
    }
}
