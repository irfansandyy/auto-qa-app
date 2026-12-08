<?php

namespace App\Services;

class QaDecisionSchemas
{
    public const GUIDED_BROWSER_TOOLS = ['click', 'fill', 'select', 'press', 'navigate', 'observe', 'remember', 'assert_result', 'assert_layout', 'finish_scenario', 'not_tested'];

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

    public static function guidedPlan(): array
    {
        return self::object(['scenarios' => ['type' => 'array', 'items' => self::object([
            'title' => ['type' => 'string'], 'expected' => ['type' => 'string'],
            'sector' => ['type' => 'string', 'enum' => ['ui', 'ux', 'backend']],
        ], ['title', 'expected', 'sector'])]], ['scenarios']);
    }

    public static function guidedAction(): array
    {
        $action = self::object([
            'tool' => ['type' => 'string', 'enum' => self::GUIDED_BROWSER_TOOLS],
            'id' => ['type' => 'string'], 'other' => ['type' => 'string'], 'checkpoint' => ['type' => 'string'],
            'check' => ['type' => 'string'],
            ...self::actionArguments(),
        ], ['tool']);

        return self::object(['actions' => ['type' => 'array', 'items' => $action]], ['actions']);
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
