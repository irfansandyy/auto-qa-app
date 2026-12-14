<?php

namespace Tests\Unit;

use App\Services\GuidedBrowserReview;
use App\Services\NativeRepair;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The tool declarations are the contract between TRACE and the model provider.
 * These tests pin the tool names and argument rules, and make sure every tool is
 * described in docs/AGENT_TOOLS.md so the reference does not drift from the code.
 */
class AgentToolDeclarationsTest extends TestCase
{
    private const GUIDED_TOOLS = ['navigate', 'inspect_page', 'interact', 'report_bug', 'finish_qa'];

    private const REPAIR_TOOLS = [
        'search_source',
        'read_source',
        'read_files',
        'stage_edit',
        'stage_edits',
        'write_file',
        'sandbox_exec',
        'sandbox_http_check',
        'candidate_diff',
        'verification_capability',
        'stage_regression',
        'verify_candidate',
        'finish_repair',
    ];

    /** @return list<array<string, mixed>> */
    private static function rawRepairTools(): array
    {
        $method = new ReflectionMethod(NativeRepair::class, 'tools');

        return $method->invoke(null);
    }

    /**
     * Decode the declarations the way the provider receives them: as JSON.
     *
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    private static function asSent(array $tools): array
    {
        return json_decode(json_encode($tools, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    private static function guidedTools(): array
    {
        return self::asSent(GuidedBrowserReview::tools());
    }

    /** @return list<array<string, mixed>> */
    private static function repairTools(): array
    {
        return self::asSent(self::rawRepairTools());
    }

    /** @return array<string, array{0: string}> */
    public static function toolSets(): array
    {
        return [
            'guided browser review' => ['guided'],
            'native repair' => ['repair'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function tools(string $set): array
    {
        return $set === 'guided' ? self::guidedTools() : self::repairTools();
    }

    public function test_guided_review_exposes_the_documented_tools_in_order(): void
    {
        $this->assertSame(self::GUIDED_TOOLS, array_column(self::guidedTools(), 'name'));
    }

    public function test_native_repair_exposes_the_documented_tools_in_order(): void
    {
        $this->assertSame(self::REPAIR_TOOLS, array_column(self::repairTools(), 'name'));
    }

    #[DataProvider('toolSets')]
    public function test_every_tool_has_a_name_description_and_object_parameters(string $set): void
    {
        foreach ($this->tools($set) as $tool) {
            $name = $tool['name'] ?? null;

            $this->assertIsString($name);
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $name, 'Tool names must be snake_case.');
            $this->assertIsString($tool['description'] ?? null, "{$name} needs a description.");
            $this->assertNotSame('', trim($tool['description']), "{$name} needs a description.");
            $this->assertSame('object', $tool['parameters']['type'] ?? null, "{$name} parameters must be an object.");
            $this->assertIsArray($tool['parameters']['properties'] ?? null, "{$name} must list its properties.");
        }
    }

    #[DataProvider('toolSets')]
    public function test_tool_names_are_unique(string $set): void
    {
        $names = array_column($this->tools($set), 'name');

        $this->assertSame($names, array_values(array_unique($names)));
    }

    #[DataProvider('toolSets')]
    public function test_required_arguments_are_declared_properties(string $set): void
    {
        foreach ($this->tools($set) as $tool) {
            $properties = array_keys($tool['parameters']['properties']);

            foreach ($tool['parameters']['required'] ?? [] as $required) {
                $this->assertContains($required, $properties, "{$tool['name']} requires undeclared argument {$required}.");
            }
        }
    }

    public function test_guided_review_tools_reject_unknown_arguments(): void
    {
        foreach (self::guidedTools() as $tool) {
            $this->assertFalse(
                $tool['parameters']['additionalProperties'] ?? true,
                "{$tool['name']} must set additionalProperties to false.",
            );
        }
    }

    #[DataProvider('toolSets')]
    public function test_every_property_has_a_type_and_description(string $set): void
    {
        foreach ($this->tools($set) as $tool) {
            foreach ($tool['parameters']['properties'] as $property => $schema) {
                $this->assertArrayHasKey('type', $schema, "{$tool['name']}.{$property} needs a type.");
                $this->assertNotSame('', trim((string) ($schema['description'] ?? '')), "{$tool['name']}.{$property} needs a description.");
            }
        }
    }

    #[DataProvider('toolSets')]
    public function test_properties_are_sent_as_json_objects_even_when_empty(string $set): void
    {
        $raw = $set === 'guided' ? GuidedBrowserReview::tools() : self::rawRepairTools();
        $json = json_encode($raw, JSON_THROW_ON_ERROR);
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        foreach ($decoded as $tool) {
            $this->assertInstanceOf(
                \stdClass::class,
                $tool->parameters->properties,
                "{$tool->name} properties must encode as a JSON object, not an array.",
            );
        }
        $this->assertStringNotContainsString('"properties":[]', $json);
    }

    public function test_interact_only_allows_the_supported_actions(): void
    {
        $interact = collect(self::guidedTools())->firstWhere('name', 'interact');

        $this->assertSame(['action', 'role_or_selector'], $interact['parameters']['required']);
        $this->assertSame(
            ['click', 'fill', 'hover', 'scroll', 'press'],
            $interact['parameters']['properties']['action']['enum'],
        );
    }

    public function test_interact_tells_the_model_never_to_fill_password_fields(): void
    {
        $interact = collect(self::guidedTools())->firstWhere('name', 'interact');

        $this->assertStringContainsString('NEVER call fill on input[type=password]', $interact['description']);
        $this->assertStringContainsString('input[type=password]', $interact['parameters']['properties']['value']['description']);
    }

    public function test_inspect_page_and_parameterless_repair_tools_take_no_arguments(): void
    {
        $tools = collect([...self::guidedTools(), ...self::repairTools()])->keyBy('name');

        foreach (['inspect_page', 'candidate_diff', 'verification_capability', 'verify_candidate'] as $name) {
            $this->assertSame([], $tools[$name]['parameters']['properties'], "{$name} should take no arguments.");
            $this->assertSame([], $tools[$name]['parameters']['required'] ?? [], "{$name} should take no arguments.");
        }
    }

    public function test_report_bug_requires_the_evidence_fields(): void
    {
        $reportBug = collect(self::guidedTools())->firstWhere('name', 'report_bug');
        $properties = $reportBug['parameters']['properties'];

        foreach (['title', 'severity', 'category', 'reproduction_steps'] as $field) {
            $this->assertContains($field, $reportBug['parameters']['required'], "report_bug must require {$field}.");
        }
        $this->assertSame(['ui', 'functional', 'console_error', 'network_error'], $properties['category']['enum']);
        $this->assertSame('array', $properties['reproduction_steps']['type']);
    }

    public function test_finish_tools_close_their_loops(): void
    {
        $guided = collect(self::guidedTools())->firstWhere('name', 'finish_qa');
        $repair = collect(self::repairTools())->firstWhere('name', 'finish_repair');

        $this->assertContains('summary', $guided['parameters']['required']);
        $this->assertContains('diagnosis', $repair['parameters']['required']);
    }

    public function test_every_tool_is_documented_in_the_agent_tools_reference(): void
    {
        $path = base_path('docs/AGENT_TOOLS.md');
        $this->assertFileExists($path);
        $doc = (string) file_get_contents($path);

        foreach ([...self::GUIDED_TOOLS, ...self::REPAIR_TOOLS] as $name) {
            $this->assertStringContainsString("### `{$name}`", $doc, "docs/AGENT_TOOLS.md is missing a section for {$name}.");
        }
    }

    public function test_required_arguments_appear_in_the_agent_tools_reference(): void
    {
        $doc = (string) file_get_contents(base_path('docs/AGENT_TOOLS.md'));

        foreach ([...self::guidedTools(), ...self::repairTools()] as $tool) {
            foreach ($tool['parameters']['required'] ?? [] as $required) {
                $this->assertStringContainsString(
                    "| `{$required}` |",
                    $doc,
                    "docs/AGENT_TOOLS.md does not document {$tool['name']}.{$required}.",
                );
            }
        }
    }
}
