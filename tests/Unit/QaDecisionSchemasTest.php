<?php

namespace Tests\Unit;

use App\Services\QaDecisionSchemas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * These JSON schemas are sent to model providers as structured-output contracts.
 * Providers reject schemas that are not strict, so every object must list its
 * properties, require only known keys, and forbid additional properties.
 */
class QaDecisionSchemasTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function schemas(): array
    {
        return [
            'browserAction' => ['browserAction'],
            'sourceSelection' => ['sourceSelection'],
            'repair' => ['repair'],
            'repairEdits' => ['repairEdits'],
            'controlPlan' => ['controlPlan'],
            'browserPlan' => ['browserPlan'],
            'repairPlan' => ['repairPlan'],
        ];
    }

    #[DataProvider('schemas')]
    public function test_every_object_in_schema_is_strict(string $method): void
    {
        $schema = QaDecisionSchemas::$method();

        $this->assertSame('object', $schema['type']);
        $this->assertStrictObjects($schema, $method);
    }

    #[DataProvider('schemas')]
    public function test_schema_is_json_encodable(string $method): void
    {
        $json = json_encode(QaDecisionSchemas::$method(), JSON_THROW_ON_ERROR);

        $this->assertSame(QaDecisionSchemas::$method(), json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_browser_action_lists_supported_tools(): void
    {
        $schema = QaDecisionSchemas::browserAction();

        $this->assertSame(['tool'], $schema['required']);
        $this->assertSame(
            ['click', 'fill', 'select', 'press', 'navigate', 'assert_text', 'assert_url', 'finish'],
            $schema['properties']['tool']['enum'],
        );
        $this->assertSame(['passed', 'blocked'], $schema['properties']['outcome']['enum']);
    }

    public function test_control_plan_actions_cannot_finish_the_run(): void
    {
        $action = QaDecisionSchemas::controlPlan()['properties']['actions']['items'];

        $this->assertNotContains('finish', $action['properties']['tool']['enum']);
        $this->assertSame(['assert_text', 'assert_url'],
            QaDecisionSchemas::controlPlan()['properties']['original_assertion']['properties']['tool']['enum']);
    }

    public function test_press_key_is_limited_to_safe_keys(): void
    {
        $keys = QaDecisionSchemas::browserAction()['properties']['key']['enum'];

        $this->assertSame(['Enter', 'Tab', 'Escape', 'Space', 'ArrowDown', 'ArrowUp'], $keys);
        $this->assertSame($keys, QaDecisionSchemas::controlPlan()['properties']['actions']['items']['properties']['key']['enum']);
    }

    public function test_repair_edits_require_exact_before_and_after_text(): void
    {
        $schema = QaDecisionSchemas::repairEdits();

        $this->assertSame(['diagnosis', 'edits', 'regression_test', 'regression_source'], $schema['required']);
        $this->assertSame(['path', 'before', 'after'], $schema['properties']['edits']['items']['required']);
    }

    public function test_repair_patch_files_map_paths_to_file_contents(): void
    {
        $patchFiles = QaDecisionSchemas::repair()['properties']['patch_files'];

        $this->assertSame('object', $patchFiles['type']);
        $this->assertSame(['type' => 'string'], $patchFiles['additionalProperties']);
    }

    public function test_repair_plan_finding_ids_are_integers(): void
    {
        $findingPlan = QaDecisionSchemas::repairPlan()['properties']['finding_plans']['items'];

        $this->assertSame(['type' => 'integer'], $findingPlan['properties']['finding_ids']['items']);
        $this->assertSame(['finding_ids', 'category', 'strategy', 'files_to_modify'], $findingPlan['required']);
    }

    public function test_browser_plan_minimum_actions_is_optional(): void
    {
        $schema = QaDecisionSchemas::browserPlan();

        $this->assertSame('integer', $schema['properties']['min_recommended_actions']['type']);
        $this->assertNotContains('min_recommended_actions', $schema['required']);
    }

    /** @param  array<string, mixed>  $node */
    private function assertStrictObjects(array $node, string $path): void
    {
        if (($node['type'] ?? null) === 'object' && isset($node['properties'])) {
            $this->assertFalse($node['additionalProperties'], "$path must forbid additional properties");
            $this->assertIsArray($node['required'], "$path must list required keys");
            $this->assertTrue(array_is_list($node['required']), "$path required keys must be a list");
            $this->assertSame([], array_diff($node['required'], array_keys($node['properties'])),
                "$path requires keys that are not defined");
            foreach ($node['properties'] as $name => $property) {
                $this->assertArrayHasKey('type', $property, "$path.$name must declare a type");
                $this->assertStrictObjects($property, "$path.$name");
            }
        }

        if (($node['type'] ?? null) === 'array') {
            $this->assertArrayHasKey('items', $node, "$path must declare item type");
            $this->assertStrictObjects($node['items'], $path.'[]');
        }
    }
}
