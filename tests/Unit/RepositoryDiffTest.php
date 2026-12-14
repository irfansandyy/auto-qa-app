<?php

namespace Tests\Unit;

use App\Services\RepositoryDiff;
use PHPUnit\Framework\TestCase;

class RepositoryDiffTest extends TestCase
{
    private const CHANGED_PATCH = "@@ -1,3 +1,3 @@\n a\n-b\n+B\n c";

    public function test_identical_content_produces_an_empty_patch(): void
    {
        $this->assertSame(
            ['patch' => '', 'additions' => 0, 'deletions' => 0],
            (new RepositoryDiff)->between("same\n", "same\n"),
        );
    }

    public function test_changed_line_is_shown_with_surrounding_context(): void
    {
        $diff = (new RepositoryDiff)->between("a\nb\nc\n", "a\nB\nc\n");

        $this->assertSame(self::CHANGED_PATCH, $diff['patch']);
        $this->assertSame(1, $diff['additions']);
        $this->assertSame(1, $diff['deletions']);
    }

    public function test_context_is_limited_to_three_lines_on_each_side(): void
    {
        $before = implode('', array_map(fn (int $n): string => "line {$n}\n", range(1, 10)));
        $after = str_replace("line 5\n", "line five\n", $before);

        $diff = (new RepositoryDiff)->between($before, $after);

        $this->assertSame(implode("\n", [
            '@@ -2,7 +2,7 @@',
            ' line 2', ' line 3', ' line 4',
            '-line 5',
            '+line five',
            ' line 6', ' line 7', ' line 8',
        ]), $diff['patch']);
    }

    public function test_added_lines_are_counted_without_deletions(): void
    {
        $diff = (new RepositoryDiff)->between("a\nc\n", "a\nb\nc\n");

        $this->assertSame("@@ -1,2 +1,3 @@\n a\n+b\n c", $diff['patch']);
        $this->assertSame(1, $diff['additions']);
        $this->assertSame(0, $diff['deletions']);
    }

    public function test_missing_trailing_newline_is_marked(): void
    {
        $diff = (new RepositoryDiff)->between('a', 'b');

        $this->assertSame(implode("\n", [
            '@@ -1,1 +1,1 @@',
            '-a',
            '\ No newline at end of file',
            '+b',
            '\ No newline at end of file',
        ]), $diff['patch']);
    }

    public function test_oversized_content_is_not_diffed(): void
    {
        $this->assertNull((new RepositoryDiff)->between(str_repeat("a\n", 70_000), str_repeat("b\n", 70_000)));
    }

    public function test_changed_lines_are_found_on_the_requested_side(): void
    {
        $diff = new RepositoryDiff;

        $this->assertTrue($diff->containsChangedLine(self::CHANGED_PATCH, 2, 'LEFT'));
        $this->assertTrue($diff->containsChangedLine(self::CHANGED_PATCH, 2, 'RIGHT'));
        $this->assertFalse($diff->containsChangedLine(self::CHANGED_PATCH, 1, 'RIGHT'), 'Context lines are not changes.');
        $this->assertFalse($diff->containsChangedLine(self::CHANGED_PATCH, 3, 'LEFT'));
    }

    public function test_invalid_arguments_never_match_a_changed_line(): void
    {
        $diff = new RepositoryDiff;

        $this->assertFalse($diff->containsChangedLine(null, 2, 'LEFT'));
        $this->assertFalse($diff->containsChangedLine(self::CHANGED_PATCH, 0, 'LEFT'));
        $this->assertFalse($diff->containsChangedLine(self::CHANGED_PATCH, 2, 'CENTER'));
        $this->assertFalse($diff->containsChangedLine("-b\n+B", 1, 'LEFT'), 'Rows before a hunk header are ignored.');
    }
}
