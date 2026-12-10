<?php

namespace Tests\Unit;

use App\Support\SafeMarkdown;
use PHPUnit\Framework\TestCase;

class SafeMarkdownTest extends TestCase
{
    public function test_returns_empty_string_for_null_or_blank_input(): void
    {
        $this->assertSame('', SafeMarkdown::toHtml(null));
        $this->assertSame('', SafeMarkdown::toHtml(''));
        $this->assertSame('', SafeMarkdown::toHtml("   \n\t  "));
    }

    public function test_escapes_html_and_xss_payloads_in_prose_and_code_blocks(): void
    {
        $input = implode("\n\n", [
            'Unsafe <script>alert("xss")</script> and <img src=x onerror=alert(1)> and <svg onload=\'alert(1)\'>.',
            'Inline `<script>evil()</script>` stays escaped.',
            "```html\n<script>alert('fence')</script>\n**not bold**\n```",
        ]);

        $html = SafeMarkdown::toHtml($input);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringContainsString('&lt;svg onload=&#039;alert(1)&#039;&gt;', $html);
        $this->assertStringContainsString('<code>&lt;script&gt;evil()&lt;/script&gt;</code>', $html);
        $this->assertStringContainsString("<pre><code>&lt;script&gt;alert(&#039;fence&#039;)&lt;/script&gt;\n**not bold**</code></pre>", $html);
    }

    public function test_renders_headings_blockquotes_lists_and_paragraphs_with_line_breaks(): void
    {
        $input = implode("\n", [
            '### Root cause summary',
            '',
            '> Checking `QaRun::progressSummary()`',
            '> Second line',
            '',
            '- First bullet',
            '* Second bullet',
            '',
            '1. Step one',
            '2. Step two',
            '',
            'Line one',
            'Line two',
        ]);

        $html = SafeMarkdown::toHtml($input);

        $this->assertStringContainsString('<h4 class="agent-md-h">Root cause summary</h4>', $html);
        $this->assertStringContainsString('<blockquote><p>Checking <code>QaRun::progressSummary()</code><br>Second line</p></blockquote>', $html);
        $this->assertStringContainsString('<ul><li>First bullet</li><li>Second bullet</li></ul>', $html);
        $this->assertStringContainsString('<ol><li>Step one</li><li>Step two</li></ol>', $html);
        $this->assertStringContainsString('<p>Line one<br>Line two</p>', $html);
    }

    public function test_formats_emphasis_without_mangling_snake_case_names(): void
    {
        $input = 'Check **bold**, __strong__, *italic*, _emphasized_, and preserve snake_case_names and my_long_variable_name.';

        $html = SafeMarkdown::toHtml($input);

        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<strong>strong</strong>', $html);
        $this->assertStringContainsString('<em>italic</em>', $html);
        $this->assertStringContainsString('<em>emphasized</em>', $html);
        $this->assertStringContainsString('snake_case_names', $html);
        $this->assertStringContainsString('my_long_variable_name', $html);
        $this->assertStringNotContainsString('<em>case</em>', $html);
        $this->assertStringNotContainsString('<em>long</em>', $html);
    }

    public function test_allows_only_http_and_https_links_and_blocks_unsafe_schemes(): void
    {
        $input = implode(' ', [
            '[Docs](https://example.com/docs?a=1&b=2)',
            '[Local](http://localhost:8000/home)',
            '[JS](javascript:alert(1))',
            '[Data](data:text/html,<script>alert(1)</script>)',
            '[VBS](vbscript:msgbox(1))',
            '[Attr](https://example.com"onclick="alert(1))',
        ]);

        $html = SafeMarkdown::toHtml($input);

        $this->assertSame(2, substr_count($html, '<a '));
        $this->assertStringContainsString('<a href="https://example.com/docs?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">Docs</a>', $html);
        $this->assertStringContainsString('<a href="http://localhost:8000/home" target="_blank" rel="noopener noreferrer">Local</a>', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringNotContainsString('href="data:', $html);
        $this->assertStringNotContainsString('href="vbscript:', $html);
        $this->assertStringNotContainsString('href="https://example.com&quot;', $html);
    }
}
