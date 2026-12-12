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

    public function test_diagnosis_html_restores_legacy_squished_markdown_and_preserves_ordered_list_numbers(): void
    {
        $squished = 'Completed repairs in sandbox: 1. **Dashboard JavaScript (`public/dashboard.js`, Finding #152)**: - Normalized query with `.toLowerCase()` in `applyFilters()`. - Verified syntax via `node --check public/dashboard.js` (exit 0). 2. **Security Headers (`app/Http/Middleware/SecurityHeaders.php`)**: - Enforced `Referrer-Policy: strict-origin-when-cross-origin`. - `php -l` passed on all files.';

        $html = SafeMarkdown::toDiagnosisHtml($squished);

        $this->assertStringContainsString('<p>Completed repairs in sandbox:</p>', $html);
        $this->assertStringContainsString('<ol><li><strong>Dashboard JavaScript (<code>public/dashboard.js</code>, Finding #152)</strong>:</li></ol>', $html);
        $this->assertStringContainsString('<ul><li>Normalized query with <code>.toLowerCase()</code> in <code>applyFilters()</code>.</li><li>Verified syntax via <code>node --check public/dashboard.js</code> (exit 0).</li></ul>', $html);
        $this->assertStringContainsString('<ol start="2"><li><strong>Security Headers (<code>app/Http/Middleware/SecurityHeaders.php</code>)</strong>:</li></ol>', $html);
        $this->assertStringContainsString('<li>Enforced <code>Referrer-Policy: strict-origin-when-cross-origin</code>.</li>', $html);
        $this->assertStringContainsString('<li><code>php -l</code> passed on all files.</li>', $html);
        $this->assertStringNotContainsString('**Dashboard JavaScript', $html);
    }

    public function test_diagnosis_html_renders_multiline_markdown_and_escapes_html(): void
    {
        $multiline = "Summary line\n\n1. **First fix**:\n- Updated `app.js` with <script>alert(1)</script>\n\n2. **Second fix**:\n- Verified `phpunit`";

        $html = SafeMarkdown::toDiagnosisHtml($multiline);

        $this->assertStringContainsString('<p>Summary line</p>', $html);
        $this->assertStringContainsString('<ol><li><strong>First fix</strong>:</li></ol>', $html);
        $this->assertStringContainsString('<ol start="2"><li><strong>Second fix</strong>:</li></ol>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }
}
