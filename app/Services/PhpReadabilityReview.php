<?php

namespace App\Services;

use PhpToken;

final class PhpReadabilityReview
{
    /**
     * @param  list<PhpToken>  $tokens
     * @return list<array{rule: string, line: int, title: string, expected: string, actual: string, remediation: string}>
     */
    public function findings(array $tokens): array
    {
        $findings = [];
        for ($index = 0; isset($tokens[$index]); $index++) {
            if (! $tokens[$index]->is(T_FUNCTION)) {
                continue;
            }
            $name = ($tokens[$index + 1]->text ?? null) === '&' ? $index + 2 : $index + 1;
            if (! ($tokens[$name] ?? null)?->is(T_STRING)) {
                continue;
            }

            $start = $tokens[$index]->line;
            [$end, $parameters] = $this->parameters($tokens, $name + 1);
            if ($parameters > 6 && ! isset($findings['parameter-count'])) {
                $findings['parameter-count'] = [
                    'rule' => 'readability.php-parameter-count',
                    'line' => $start,
                    'title' => 'Long PHP parameter list',
                    'expected' => 'Callers can understand the method inputs at a glance.',
                    'actual' => "This declaration has {$parameters} parameters.",
                    'remediation' => 'Group related business values when they share an invariant or split unrelated responsibilities. Keep externally defined signatures compatible.',
                ];
            }

            $body = $end + 1;
            while (isset($tokens[$body]) && ! $tokens[$body]->is(['{', ';'])) {
                $body++;
            }
            if (! ($tokens[$body] ?? null)?->is('{')) {
                $index = $body;

                continue;
            }

            [$index, $depth] = $this->body($tokens, $body);
            $lines = $tokens[$index]->line - $start + 1;
            if ($lines > 70 && ! isset($findings['function-length'])) {
                $findings['function-length'] = [
                    'rule' => 'readability.php-function-length',
                    'line' => $start,
                    'title' => 'Long PHP function',
                    'expected' => 'The operation has a clear responsibility and a readable main path.',
                    'actual' => "This declaration spans {$lines} source lines.",
                    'remediation' => 'Extract separate operations where they have distinct responsibilities and keep the calling path easy to follow.',
                ];
            }
            if ($depth > 4 && ! isset($findings['block-nesting'])) {
                $findings['block-nesting'] = [
                    'rule' => 'readability.php-block-nesting',
                    'line' => $start,
                    'title' => 'Deeply nested PHP function',
                    'expected' => 'A reader can follow conditions and significant side effects without deep nesting.',
                    'actual' => "This declaration contains {$depth} nested brace blocks.",
                    'remediation' => 'Use early exits or extract a coherent step to reduce nesting. Verify the order of side effects with a regression test.',
                ];
            }
        }

        return array_values($findings);
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return array{int, int}
     */
    private function parameters(array $tokens, int $opening): array
    {
        $count = 0;
        $depth = 1;
        for ($cursor = $opening + 1; isset($tokens[$cursor]); $cursor++) {
            $token = $tokens[$cursor];
            if ($token->is(['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is([')', ']', '}']) && --$depth === 0) {
                return [$cursor, $count];
            } elseif ($token->is(T_VARIABLE) && $depth === 1) {
                $count++;
            }
        }

        return [array_key_last($tokens), $count];
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return array{int, int}
     */
    private function body(array $tokens, int $opening): array
    {
        $depth = $max = $interpolation = 0;
        for ($cursor = $opening + 1; isset($tokens[$cursor]); $cursor++) {
            $token = $tokens[$cursor];
            if ($token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) || ($interpolation > 0 && $token->is('{'))) {
                $interpolation++;
            } elseif ($interpolation > 0 && $token->is('}')) {
                $interpolation--;
            } elseif ($token->is('{')) {
                $max = max($max, ++$depth);
            } elseif ($token->is('}') && $depth-- === 0) {
                return [$cursor, $max];
            }
        }

        return [array_key_last($tokens), $max];
    }
}
