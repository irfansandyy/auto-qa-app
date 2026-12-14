<?php

namespace Tests\Unit;

use App\Services\PhpReadabilityReview;
use PhpToken;
use PHPUnit\Framework\TestCase;

class PhpReadabilityReviewTest extends TestCase
{
    public function test_short_simple_functions_have_no_findings(): void
    {
        $this->assertSame([], $this->review('function add($a, $b) { return $a + $b; }'));
    }

    public function test_more_than_six_parameters_is_reported_at_the_declaration_line(): void
    {
        $findings = $this->review("\n\nfunction many(\$a, \$b, \$c, \$d, \$e, \$f, \$g) {}");

        $this->assertCount(1, $findings);
        $this->assertSame('readability.php-parameter-count', $findings[0]['rule']);
        $this->assertSame(3, $findings[0]['line']);
        $this->assertSame('This declaration has 7 parameters.', $findings[0]['actual']);
    }

    public function test_six_parameters_are_allowed(): void
    {
        $this->assertSame([], $this->review('function six($a, $b, $c, $d, $e, $f) {}'));
    }

    public function test_default_array_values_do_not_count_as_parameters(): void
    {
        $this->assertSame([], $this->review('function options($a, $b = [1, 2], $c = ["x" => 1], $d = null) {}'));
    }

    public function test_function_longer_than_seventy_lines_is_reported(): void
    {
        $body = str_repeat("    \$value = 1;\n", 75);
        $findings = $this->review("function long() {\n{$body}}");

        $this->assertSame(['readability.php-function-length'], array_column($findings, 'rule'));
        $this->assertSame('This declaration spans 77 source lines.', $findings[0]['actual']);
    }

    public function test_more_than_four_nested_blocks_is_reported(): void
    {
        $findings = $this->review('function deep($x) { if ($x) { if ($x) { if ($x) { if ($x) { if ($x) { return 1; } } } } } }');

        $this->assertSame(['readability.php-block-nesting'], array_column($findings, 'rule'));
        $this->assertSame('This declaration contains 5 nested brace blocks.', $findings[0]['actual']);
    }

    public function test_four_nested_blocks_are_allowed(): void
    {
        $this->assertSame([], $this->review('function nested($x) { if ($x) { if ($x) { if ($x) { if ($x) { return 1; } } } } }'));
    }

    public function test_string_interpolation_braces_do_not_count_as_nesting(): void
    {
        $this->assertSame([], $this->review('function greet($u) { if ($u) { if ($u) { if ($u) { if ($u) { return "Hi {$u->name} ${u}"; } } } } }'));
    }

    public function test_each_rule_is_reported_only_once_per_file(): void
    {
        $findings = $this->review('function a($a, $b, $c, $d, $e, $f, $g) {} function b($a, $b, $c, $d, $e, $f, $g) {}');

        $this->assertCount(1, $findings);
    }

    public function test_closures_and_bodyless_methods_are_handled(): void
    {
        $this->assertSame([], $this->review('$f = function ($a, $b, $c, $d, $e, $f, $g) { return 1; };'), 'Closures have no name to report.');

        $findings = $this->review('interface Store { public function save($a, $b, $c, $d, $e, $f, $g); }');

        $this->assertSame(['readability.php-parameter-count'], array_column($findings, 'rule'));
    }

    public function test_by_reference_functions_are_reviewed(): void
    {
        $findings = $this->review('function &many($a, $b, $c, $d, $e, $f, $g) { return $a; }');

        $this->assertSame(['readability.php-parameter-count'], array_column($findings, 'rule'));
    }

    private function review(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize('<?php '.$code, TOKEN_PARSE),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        return (new PhpReadabilityReview)->findings($tokens);
    }
}
