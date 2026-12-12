<?php

namespace App\Support;

class SafeMarkdown
{
    private const MAX_DEPTH = 4;

    /**
     * Convert untrusted model markdown into strictly sanitized HTML.
     */
    public static function toHtml(?string $markdown): string
    {
        if (! is_string($markdown) || trim($markdown) === '') {
            return '';
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $normalized = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $normalized) ?? '';
        if (trim($normalized) === '') {
            return '';
        }

        return self::renderBlocks(explode("\n", $normalized), 0);
    }

    /**
     * Render repair diagnosis markdown, restoring structure for legacy single-line squished summaries.
     */
    public static function toDiagnosisHtml(?string $markdown): string
    {
        if (! is_string($markdown) || trim($markdown) === '') {
            return '';
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        if (! str_contains($normalized, "\n")) {
            $normalized = self::restoreSquishedMarkdown($normalized);
        }

        return self::toHtml($normalized);
    }

    private static function restoreSquishedMarkdown(string $text): string
    {
        $codePlaceholders = [];
        $protected = preg_replace_callback(
            '/(?<!`)(``)(?!`)(.+?)(?<!`)\1(?!`)|(?<!`)(`)(?!`)([^`\n]+?)(?<!`)\3(?!`)/',
            static function (array $matches) use (&$codePlaceholders): string {
                $token = "\x02SQCODE".count($codePlaceholders)."\x03";
                $codePlaceholders[$token] = $matches[0];

                return $token;
            },
            $text,
        ) ?? $text;

        $hasNumberedBold = preg_match('/(?<=[:.)])\s+\d+\.\s+\*\*/u', $protected) === 1
            || preg_match('/^\d+\.\s+\*\*/u', ltrim($protected)) === 1;
        $hasBulletAfterColon = preg_match('/:\s+-\s+(?=[A-Z\x02])/u', $protected) === 1;

        if ($hasNumberedBold) {
            $protected = preg_replace('/(?<=[:.)])\s+(\d+\.\s+\*\*)/u', "\n\n$1", $protected) ?? $protected;
        }

        if ($hasNumberedBold || $hasBulletAfterColon) {
            $protected = preg_replace('/(?<=[:.)])\s+-\s+(?=[A-Z\x02])/u', "\n- ", $protected) ?? $protected;
        }

        return $codePlaceholders !== [] ? strtr($protected, $codePlaceholders) : $protected;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function renderBlocks(array $lines, int $depth): string
    {
        $blocks = [];
        $paragraph = [];

        $flushParagraph = static function () use (&$paragraph, &$blocks): void {
            if ($paragraph === []) {
                return;
            }
            $rendered = array_map(static fn (string $line): string => self::renderInline($line), $paragraph);
            $blocks[] = '<p>'.implode('<br>', $rendered).'</p>';
            $paragraph = [];
        };

        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];

            if (preg_match('/^[ \t]{0,3}```[^`\n]*$/', $line) === 1) {
                $flushParagraph();
                $codeLines = [];
                for ($i++; $i < $count; $i++) {
                    if (preg_match('/^[ \t]{0,3}```[ \t]*$/', $lines[$i]) === 1) {
                        break;
                    }
                    $codeLines[] = $lines[$i];
                }
                $blocks[] = '<pre><code>'.self::escapeHtml(implode("\n", $codeLines)).'</code></pre>';

                continue;
            }

            if (trim($line) === '') {
                $flushParagraph();

                continue;
            }

            if (preg_match('/^[ \t]{0,3}#{1,6}[ \t]+(.+?)[ \t]*$/', $line, $headingMatch) === 1) {
                $flushParagraph();
                $headingText = preg_replace('/[ \t]+#+$/', '', $headingMatch[1]) ?? $headingMatch[1];
                $blocks[] = '<h4 class="agent-md-h">'.self::renderInline($headingText).'</h4>';

                continue;
            }

            if (preg_match('/^[ \t]{0,3}> ?(.*)$/', $line) === 1) {
                $flushParagraph();
                $quoteLines = [];
                while ($i < $count && preg_match('/^[ \t]{0,3}> ?(.*)$/', $lines[$i], $quoteMatch) === 1) {
                    $quoteLines[] = $quoteMatch[1];
                    $i++;
                }
                $i--;
                if ($depth < self::MAX_DEPTH) {
                    $inner = self::renderBlocks($quoteLines, $depth + 1);
                } else {
                    $inner = '<p>'.implode('<br>', array_map(static fn (string $qLine): string => self::renderInline($qLine), $quoteLines)).'</p>';
                }
                if ($inner !== '') {
                    $blocks[] = '<blockquote>'.$inner.'</blockquote>';
                }

                continue;
            }

            if (preg_match('/^[ \t]*[-*][ \t]+(\S.*)$/', $line) === 1) {
                $flushParagraph();
                $items = [];
                while ($i < $count && preg_match('/^[ \t]*[-*][ \t]+(\S.*)$/', $lines[$i], $itemMatch) === 1) {
                    $items[] = '<li>'.self::renderInline($itemMatch[1]).'</li>';
                    $i++;
                }
                $i--;
                $blocks[] = '<ul>'.implode('', $items).'</ul>';

                continue;
            }

            if (preg_match('/^[ \t]*(\d+)\.[ \t]+(\S.*)$/', $line, $firstOrdered) === 1) {
                $flushParagraph();
                $start = (int) $firstOrdered[1];
                $items = [];
                while ($i < $count && preg_match('/^[ \t]*\d+\.[ \t]+(\S.*)$/', $lines[$i], $itemMatch) === 1) {
                    $items[] = '<li>'.self::renderInline($itemMatch[1]).'</li>';
                    $i++;
                }
                $i--;
                $startAttr = $start > 1 ? ' start="'.$start.'"' : '';
                $blocks[] = '<ol'.$startAttr.'>'.implode('', $items).'</ol>';

                continue;
            }

            $paragraph[] = $line;
        }

        $flushParagraph();

        return implode("\n", $blocks);
    }

    private static function renderInline(string $text): string
    {
        $codePlaceholders = [];
        $protected = preg_replace_callback(
            '/(?<!`)(``)(?!`)(.+?)(?<!`)\1(?!`)|(?<!`)(`)(?!`)([^`\n]+?)(?<!`)\3(?!`)/',
            static function (array $matches) use (&$codePlaceholders): string {
                $rawCode = $matches[2] !== '' ? $matches[2] : ($matches[4] ?? '');
                $token = "\x02CODE".count($codePlaceholders)."\x03";
                $codePlaceholders[$token] = '<code>'.self::escapeHtml($rawCode).'</code>';

                return $token;
            },
            $text,
        ) ?? $text;

        $escaped = self::escapeHtml($protected);

        $linkPlaceholders = [];
        $escaped = preg_replace_callback(
            '/\[([^\[\]\n]+)\]\(([^()\s\n]+)\)/',
            static function (array $matches) use (&$linkPlaceholders): string {
                $label = $matches[1];
                $url = $matches[2];
                if (! self::isSafeUrl($url)) {
                    return $matches[0];
                }
                $token = "\x02LINK".count($linkPlaceholders)."\x03";
                $linkPlaceholders[$token] = '<a href="'.$url.'" target="_blank" rel="noopener noreferrer">'.self::formatEmphasis($label).'</a>';

                return $token;
            },
            $escaped,
        ) ?? $escaped;

        $formatted = self::formatEmphasis($escaped);
        if ($linkPlaceholders !== []) {
            $formatted = strtr($formatted, $linkPlaceholders);
        }
        if ($codePlaceholders !== []) {
            $formatted = strtr($formatted, $codePlaceholders);
        }

        return $formatted;
    }

    private static function isSafeUrl(string $escapedUrl): bool
    {
        if (preg_match('/\Ahttps?:\/\/[^\/\s<>"\'`][^\s<>"\'`]*\z/i', $escapedUrl) !== 1) {
            return false;
        }

        return preg_match('/(?:&quot;|&#0?39;|&lt;|&gt;)/i', $escapedUrl) !== 1;
    }

    private static function formatEmphasis(string $text): string
    {
        $text = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<![A-Za-z0-9_])__(?=\S)(.+?)(?<=\S)__(?![A-Za-z0-9_])/u', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*(?=\S)(?!\*)(.+?)(?<=\S)(?<!\*)\*(?!\*)/u', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/(?<![A-Za-z0-9_])_(?=\S)(?!_)(.+?)(?<=\S)(?<!_)_(?![A-Za-z0-9_])/u', '<em>$1</em>', $text) ?? $text;

        return $text;
    }

    private static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
