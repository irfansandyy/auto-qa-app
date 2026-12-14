<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pins the relations described in docs/DATABASE.md: run data belongs to a run,
 * runs belong to a project, and deleting a project or run removes its children
 * while audit history keeps the event when the actor is removed.
 */
class DatabaseSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function foreignKeys(): array
    {
        return [
            'projects.user_id' => ['projects', 'user_id', 'users', 'cascade'],
            'qa_runs.project_id' => ['qa_runs', 'project_id', 'projects', 'cascade'],
            'run_steps.run_id' => ['run_steps', 'run_id', 'qa_runs', 'cascade'],
            'findings.run_id' => ['findings', 'run_id', 'qa_runs', 'cascade'],
            'repair_candidates.qa_run_id' => ['repair_candidates', 'qa_run_id', 'qa_runs', 'cascade'],
            'project_qa_memories.project_id' => ['project_qa_memories', 'project_id', 'projects', 'cascade'],
            'project_qa_memories.qa_run_id' => ['project_qa_memories', 'qa_run_id', 'qa_runs', 'set null'],
            'repository_access_grants.user_id' => ['repository_access_grants', 'user_id', 'users', 'cascade'],
            'repository_audit_events.project_id' => ['repository_audit_events', 'project_id', 'projects', 'cascade'],
            'repository_audit_events.actor_id' => ['repository_audit_events', 'actor_id', 'users', 'set null'],
        ];
    }

    #[DataProvider('foreignKeys')]
    public function test_foreign_key_points_at_the_documented_table(string $table, string $column, string $target, string $onDelete): void
    {
        $key = collect(Schema::getForeignKeys($table))
            ->first(fn (array $fk): bool => $fk['columns'] === [$column]);

        $this->assertNotNull($key, "{$table}.{$column} should be a foreign key.");
        $this->assertSame($target, $key['foreign_table']);
        $this->assertSame(['id'], $key['foreign_columns']);
        $this->assertSame($onDelete, strtolower((string) $key['on_delete']));
    }

    public function test_core_tables_exist(): void
    {
        foreach (['users', 'projects', 'qa_runs', 'run_steps', 'findings', 'repair_candidates', 'qa_rules', 'project_qa_memories'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}.");
        }
    }

    public function test_run_steps_store_ordered_tool_activity(): void
    {
        $this->assertTrue(Schema::hasColumns('run_steps', ['run_id', 'sequence', 'kind', 'summary', 'data']));
    }

    public function test_repair_candidates_keep_digest_source_and_verification(): void
    {
        $this->assertTrue(Schema::hasColumns('repair_candidates', ['qa_run_id', 'digest', 'source_sha', 'files', 'finding_ids', 'verification']));
    }

    public function test_new_runs_start_queued(): void
    {
        $status = collect(Schema::getColumns('qa_runs'))->firstWhere('name', 'status');

        $this->assertNotNull($status);
        $this->assertSame('queued', trim((string) $status['default'], "'\""));
    }

    public function test_project_slugs_are_unique(): void
    {
        $unique = collect(Schema::getIndexes('projects'))
            ->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['slug']);

        $this->assertTrue($unique, 'projects.slug should have a unique index.');
    }

    public function test_every_table_is_described_in_the_database_reference(): void
    {
        $path = base_path('docs/DATABASE.md');
        $this->assertFileExists($path);
        $doc = (string) file_get_contents($path);

        foreach (Schema::getTables() as $table) {
            $this->assertStringContainsString("### `{$table['name']}`", $doc, "docs/DATABASE.md is missing table {$table['name']}.");
        }
    }

    public function test_every_core_column_is_listed_in_the_database_reference(): void
    {
        $doc = (string) file_get_contents(base_path('docs/DATABASE.md'));

        foreach (['projects', 'qa_runs', 'run_steps', 'findings', 'repair_candidates'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertStringContainsString("| `{$column}` |", $doc, "docs/DATABASE.md does not list {$table}.{$column}.");
            }
        }
    }
}
