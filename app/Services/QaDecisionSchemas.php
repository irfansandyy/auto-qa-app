<?php

namespace App\Services;

class QaDecisionSchemas
{
    /** @return array<string, mixed> */
    public static function browserAction(): array
    {
        return self::object([
            'tool' => ['type' => 'string', 'enum' => ['click', 'fill', 'select', 'press', 'navigate', 'assert_text', 'assert_url', 'finish']],
            'id' => ['type' => 'string'],
            ...self::actionArguments(),
            'outcome' => ['type' => 'string', 'enum' => ['passed', 'blocked']],
            'summary' => ['type' => 'string'],
        ], ['tool']);
    }

    /** @return array<string, mixed> */
    public static function sourceSelection(): array
    {
        return self::object([
            'files' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], ['files']);
    }

    /** @return array<string, mixed> */
    public static function repair(): array
    {
        return self::object([
            'diagnosis' => ['type' => 'string'],
            'patch_files' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'regression_test' => ['type' => 'string'],
        ], ['diagnosis', 'patch_files', 'regression_test']);
    }

    public static function repairEdits(): array
    {
        return self::object([
            'diagnosis' => ['type' => 'string'],
            'edits' => ['type' => 'array', 'items' => self::object([
                'path' => ['type' => 'string'], 'before' => ['type' => 'string'], 'after' => ['type' => 'string'],
            ], ['path', 'before', 'after'])],
            'regression_test' => ['type' => 'string'], 'regression_source' => ['type' => 'string'],
        ], ['diagnosis', 'edits', 'regression_test', 'regression_source']);
    }

    /** @return array<string, mixed> */
    public static function controlPlan(): array
    {
        $target = self::object([
            'tag' => ['type' => 'string'],
            'role' => ['type' => 'string'],
            'label' => ['type' => 'string'],
            'text' => ['type' => 'string'],
            'type' => ['type' => 'string'],
        ]);
        $action = self::object([
            'tool' => ['type' => 'string', 'enum' => ['click', 'fill', 'select', 'press', 'navigate', 'assert_text', 'assert_url']],
            'target' => $target,
            ...self::actionArguments(),
        ], ['tool']);
        $assertion = self::object([
            'tool' => ['type' => 'string', 'enum' => ['assert_text', 'assert_url']],
            'text' => ['type' => 'string'],
            'url' => ['type' => 'string'],
        ], ['tool']);

        return self::object([
            'actions' => ['type' => 'array', 'items' => $action],
            'original_assertion' => $assertion,
        ], ['actions']);
    }

    /** @return array<string, mixed> */
    public static function browserPlan(): array
    {
        return self::object([
            'stack_summary' => ['type' => 'string'],
            'system_prompt_addendum' => ['type' => 'string'],
            'priority_flows' => ['type' => 'array', 'items' => ['type' => 'string']],
            'routes_to_visit' => ['type' => 'array', 'items' => ['type' => 'string']],
            'edge_cases' => ['type' => 'array', 'items' => ['type' => 'string']],
            'min_recommended_actions' => ['type' => 'integer'],
        ], ['stack_summary', 'system_prompt_addendum', 'priority_flows', 'routes_to_visit', 'edge_cases']);
    }

    /** @return array<string, mixed> */
    public static function repairPlan(): array
    {
        $findingPlan = self::object([
            'finding_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'category' => ['type' => 'string'],
            'strategy' => ['type' => 'string'],
            'files_to_modify' => ['type' => 'array', 'items' => ['type' => 'string']],
            'dependency_actions' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], ['finding_ids', 'category', 'strategy', 'files_to_modify']);

        return self::object([
            'stack_summary' => ['type' => 'string'],
            'system_prompt_addendum' => ['type' => 'string'],
            'finding_plans' => ['type' => 'array', 'items' => $findingPlan],
            'sandbox_commands' => ['type' => 'array', 'items' => ['type' => 'string']],
            'verification_plan' => ['type' => 'string'],
            'edge_cases_to_guard' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], ['stack_summary', 'system_prompt_addendum', 'finding_plans', 'verification_plan', 'edge_cases_to_guard']);
    }

    /** @return array<string, array<string, mixed>> */
    private static function actionArguments(): array
    {
        return [
            'value' => ['type' => 'string'],
            'key' => ['type' => 'string', 'enum' => ['Enter', 'Tab', 'Escape', 'Space', 'ArrowDown', 'ArrowUp']],
            'text' => ['type' => 'string'],
            'url' => ['type' => 'string'],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array{type: string, properties: array<string, array<string, mixed>>, required: list<string>, additionalProperties: false}
     */
    private static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }
}
