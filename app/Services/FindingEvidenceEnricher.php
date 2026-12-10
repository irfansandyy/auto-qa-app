<?php

namespace App\Services;

use App\Services\GitHub\RepositoryUrl;
use InvalidArgumentException;

class FindingEvidenceEnricher
{
    private const ALLOWED_REFERENCE_HOSTS = [
        'github.com',
        'developer.mozilla.org',
        'cheatsheetseries.owasp.org',
        'owasp.org',
        'www.w3.org',
        'web.dev',
        'laravel.com',
        'livewire.laravel.com',
        'www.php.net',
        'www.php-fig.org',
        'cwe.mitre.org',
        'nvd.nist.gov',
        'www.cve.org',
        'osv.dev',
        'packagist.org',
        'getcomposer.org',
        'docs.npmjs.com',
        'react.dev',
        'vuejs.org',
        'nextjs.org',
    ];

    /** @var array<string, list<array{label: string, url: string}>> */
    private const RULE_REFERENCES = [
        'horizontal_overflow' => [
            ['label' => 'W3C WCAG 2.2 · Reflow (SC 1.4.10)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/reflow.html'],
            ['label' => 'MDN · CSS Overflow & Responsive Layout', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/CSS/overflow'],
        ],
        'missing_viewport' => [
            ['label' => 'MDN · Viewport meta tag', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Viewport_meta_tag'],
            ['label' => 'web.dev · Responsive web design basics', 'url' => 'https://web.dev/articles/responsive-web-design-basics'],
        ],
        'missing_page_title' => [
            ['label' => 'W3C WCAG 2.2 · Page Titled (SC 2.4.2)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/page-titled.html'],
            ['label' => 'MDN · HTML <title> element', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Element/title'],
        ],
        'missing_document_language' => [
            ['label' => 'W3C WCAG 2.2 · Language of Page (SC 3.1.1)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/language-of-page.html'],
            ['label' => 'MDN · HTML lang attribute', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Global_attributes/lang'],
        ],
        'missing_image_alt' => [
            ['label' => 'W3C WCAG 2.2 · Non-text Content (SC 1.1.1)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/non-text-content.html'],
            ['label' => 'MDN · Accessible <img> alt text', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Element/img#alt'],
        ],
        'unlabeled_controls' => [
            ['label' => 'W3C WCAG 2.2 · Labels or Instructions (SC 3.3.2)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/labels-or-instructions.html'],
            ['label' => 'MDN · HTML <label> element', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Element/label'],
        ],
        'placeholder_only_controls' => [
            ['label' => 'W3C WCAG 2.2 · Labels or Instructions (SC 3.3.2)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/labels-or-instructions.html'],
            ['label' => 'MDN · Form accessibility & labels', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Element/label'],
        ],
        'unnamed_buttons' => [
            ['label' => 'W3C WCAG 2.2 · Name, Role, Value (SC 4.1.2)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/name-role-value.html'],
            ['label' => 'MDN · ARIA button role', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/Accessibility/ARIA/Roles/button_role'],
        ],
        'missing_main_heading' => [
            ['label' => 'W3C WAI · Headings & Document Structure', 'url' => 'https://www.w3.org/WAI/tutorials/page-structure/headings/'],
            ['label' => 'MDN · HTML heading elements', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTML/Element/Heading_Elements'],
        ],
        'low_contrast_sample' => [
            ['label' => 'W3C WCAG 2.2 · Contrast (Minimum) (SC 1.4.3)', 'url' => 'https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html'],
            ['label' => 'MDN · Color contrast accessibility', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/Accessibility/Understanding_WCAG/Perceivable/Color_contrast'],
        ],
        'javascript_error' => [
            ['label' => 'MDN · JavaScript error reference', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Errors'],
        ],
        'failed_resource' => [
            ['label' => 'MDN · HTTP response status codes', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Status'],
        ],
        'https' => [
            ['label' => 'OWASP · Transport Layer Security Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Transport_Layer_Security_Cheat_Sheet.html'],
            ['label' => 'MDN · Why HTTPS matters', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/Security/Transport_Layer_Security'],
        ],
        'hsts' => [
            ['label' => 'OWASP · HTTP Strict Transport Security Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Strict_Transport_Security_Cheat_Sheet.html'],
            ['label' => 'MDN · Strict-Transport-Security header', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Strict-Transport-Security'],
        ],
        'nosniff' => [
            ['label' => 'OWASP · HTTP Headers Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html'],
            ['label' => 'MDN · X-Content-Type-Options header', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Content-Type-Options'],
        ],
        'csp' => [
            ['label' => 'OWASP · Content Security Policy Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Content_Security_Policy_Cheat_Sheet.html'],
            ['label' => 'MDN · Content Security Policy (CSP)', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/CSP'],
        ],
        'frame_restriction' => [
            ['label' => 'OWASP · Clickjacking Defense Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Clickjacking_Defense_Cheat_Sheet.html'],
            ['label' => 'MDN · CSP frame-ancestors directive', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/frame-ancestors'],
        ],
        'response_start_ms' => [
            ['label' => 'web.dev · Optimize Time to First Byte (TTFB)', 'url' => 'https://web.dev/articles/optimize-ttfb'],
            ['label' => 'MDN · PerformanceNavigationTiming', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/API/PerformanceNavigationTiming'],
        ],
        'dom_content_loaded_ms' => [
            ['label' => 'web.dev · Critical Rendering Path', 'url' => 'https://web.dev/articles/critical-rendering-path'],
            ['label' => 'MDN · DOMContentLoaded event', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/API/Document/DOMContentLoaded_event'],
        ],
        'resource_count' => [
            ['label' => 'web.dev · Fast load times', 'url' => 'https://web.dev/explore/fast'],
        ],
        'measured_transfer_bytes' => [
            ['label' => 'web.dev · Reduce network payload sizes', 'url' => 'https://web.dev/articles/total-byte-weight'],
        ],
        'php_syntax' => [
            ['label' => 'PHP Manual · Language Reference', 'url' => 'https://www.php.net/manual/en/langref.php'],
        ],
        'query_inside_loop' => [
            ['label' => 'Laravel Docs · Eloquent Eager Loading (N+1 Prevention)', 'url' => 'https://laravel.com/docs/eloquent-relationships#eager-loading'],
        ],
        'destructive_forward_migration' => [
            ['label' => 'Laravel Docs · Database Migrations', 'url' => 'https://laravel.com/docs/migrations'],
        ],
        'review_foreign_key_constraint' => [
            ['label' => 'Laravel Docs · Foreign Key Constraints', 'url' => 'https://laravel.com/docs/migrations#foreign-key-constraints'],
        ],
        'debug_default' => [
            ['label' => 'Laravel Docs · Deployment & Debug Mode', 'url' => 'https://laravel.com/docs/deployment#debug-mode'],
            ['label' => 'OWASP · Error Handling Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Error_Handling_Cheat_Sheet.html'],
        ],
        'session_httponly_disabled' => [
            ['label' => 'OWASP · Session Management Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html'],
            ['label' => 'Laravel Docs · Session Configuration', 'url' => 'https://laravel.com/docs/session'],
        ],
        'literal_credential' => [
            ['label' => 'OWASP · Secrets Management Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Secrets_Management_Cheat_Sheet.html'],
            ['label' => 'CWE-798 · Hard-coded Credentials', 'url' => 'https://cwe.mitre.org/data/definitions/798.html'],
        ],
        'debug_output' => [
            ['label' => 'Laravel Docs · Error Handling & Logging', 'url' => 'https://laravel.com/docs/logging'],
            ['label' => 'OWASP · Logging Cheat Sheet', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html'],
        ],
        'empty_catch' => [
            ['label' => 'Laravel Docs · Exception Handling', 'url' => 'https://laravel.com/docs/errors'],
            ['label' => 'CWE-390 · Detection of Error Condition Without Action', 'url' => 'https://cwe.mitre.org/data/definitions/390.html'],
        ],
    ];

    /**
     * Extract a numbered, secret-scrubbed code snippet centered around $line.
     *
     * @return array{start_line: int, end_line: int, highlight_line: int, code: string}|null
     */
    public function extractSnippet(string $source, int $line, int $radius = 4, bool $redactLiterals = false): ?array
    {
        if ($source === '' || $line < 1) {
            return null;
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
        $total = count($lines);
        $target = min($total, max(1, $line));
        $start = max(1, $target - $radius);
        $end = min($total, $target + $radius);
        $pad = strlen((string) $end);

        $formatted = [];
        for ($n = $start; $n <= $end; $n++) {
            $prefix = ($n === $target ? '> ' : '  ').str_pad((string) $n, $pad, ' ', STR_PAD_LEFT).' | ';
            $formatted[] = $prefix.$this->scrubLine($lines[$n - 1] ?? '', $redactLiterals);
        }

        return [
            'start_line' => $start,
            'end_line' => $end,
            'highlight_line' => $target,
            'code' => mb_strcut(implode("\n", $formatted), 0, 2400),
        ];
    }

    public function githubPermalink(?string $repositoryUrl, ?string $sha, string $path, ?int $line = null): ?string
    {
        if (! is_string($repositoryUrl) || $repositoryUrl === ''
            || ! is_string($sha) || preg_match('/\A[a-f0-9]{40}\z/iD', $sha) !== 1
            || ! InteractiveRepairSandbox::safeRelativePath($path)) {
            return null;
        }

        try {
            $repo = RepositoryUrl::parse($repositoryUrl);
        } catch (InvalidArgumentException) {
            return null;
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
        $url = 'https://github.com/'.$repo['full_name'].'/blob/'.strtolower($sha).'/'.$encodedPath;
        if ($line !== null && $line > 0) {
            $url .= '#L'.$line;
        }

        return $url;
    }

    /**
     * Build validated external reference website links for any finding.
     *
     * @param  array<string, mixed>  $evidence
     * @return list<array{label: string, url: string}>
     */
    public function referencesFor(array $evidence): array
    {
        $refs = [];
        $seen = [];
        $add = function (string $label, string $url) use (&$refs, &$seen): void {
            if (! isset($seen[$url]) && self::isAllowedReferenceUrl($url)) {
                $seen[$url] = true;
                $refs[] = ['label' => $label, 'url' => $url];
            }
        };

        $code = is_string($evidence['code'] ?? null) ? $evidence['code'] : null;
        $rule = is_string($evidence['rule'] ?? null) ? $evidence['rule'] : null;
        $category = is_string($evidence['category'] ?? null) ? $evidence['category'] : null;
        $sector = is_string($evidence['sector'] ?? null) ? $evidence['sector'] : null;

        foreach (array_filter([$code, $rule]) as $key) {
            foreach (self::RULE_REFERENCES[$key] ?? [] as $ref) {
                $add($ref['label'], $ref['url']);
            }
        }

        if ($category === 'dependency') {
            if (is_string($advisoryUrl = $evidence['advisory_url'] ?? null)) {
                $add('Security Advisory ('.($evidence['advisory_id'] ?? 'Details').')', $advisoryUrl);
            }
            foreach ((array) ($evidence['cves'] ?? []) as $cve) {
                if (is_string($cve) && preg_match('/\ACVE-[0-9]{4}-[0-9]{4,10}\z/D', $cve) === 1) {
                    $add('NVD · '.$cve, 'https://nvd.nist.gov/vuln/detail/'.$cve);
                }
            }
            $ecosystem = is_string($evidence['ecosystem'] ?? null) ? $evidence['ecosystem'] : '';
            if (strtolower($ecosystem) === 'packagist') {
                $add('Composer · Security Audit & Updates', 'https://getcomposer.org/doc/03-cli.md#audit');
            } elseif (strtolower($ecosystem) === 'npm') {
                $add('npm · Auditing Package Dependencies', 'https://docs.npmjs.com/auditing-package-dependencies-for-security-vulnerabilities');
            }
        }

        if ($refs === []) {
            if ($sector === 'readability' || $category === 'readability') {
                $add('PHP-FIG · PSR-12 Extended Coding Style', 'https://www.php-fig.org/psr/psr-12/');
                $add('PHP Manual · Functions & Classes', 'https://www.php.net/manual/en/langref.php');
            } elseif ($category === 'console_error') {
                $add('MDN · JavaScript Error Reference', 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Errors');
            } elseif ($category === 'network_error') {
                $add('MDN · HTTP Response Status Codes', 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Status');
            } elseif ($category === 'ui' || $sector === 'ui') {
                $add('W3C WCAG 2.2 · Responsive & Visual Guidelines', 'https://www.w3.org/WAI/WCAG22/quickref/');
                $add('MDN · Responsive Design Guide', 'https://developer.mozilla.org/en-US/docs/Learn_web_development/Core/CSS_layout/Responsive_Design');
            } elseif ($category === 'functional' || $sector === 'ux') {
                $add('W3C WCAG 2.2 · Operable & Understandable UX', 'https://www.w3.org/WAI/WCAG22/quickref/');
            } elseif ($sector === 'security') {
                $add('OWASP · Web Security Cheat Sheets', 'https://cheatsheetseries.owasp.org/');
            } elseif ($sector === 'performance') {
                $add('web.dev · Core Web Vitals & Performance', 'https://web.dev/explore/fast');
            } elseif ($sector === 'database') {
                $add('Laravel Docs · Database & Eloquent', 'https://laravel.com/docs/database');
            } elseif ($sector === 'backend') {
                $add('Laravel Docs · Error Handling & Testing', 'https://laravel.com/docs/testing');
            }
        }

        return array_slice($refs, 0, 5);
    }

    public static function isAllowedReferenceUrl(string $url): bool
    {
        if (strlen($url) > 512 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return in_array($host, self::ALLOWED_REFERENCE_HOSTS, true);
    }

    private function scrubLine(string $line, bool $redactLiterals = false): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $line) ?? $line;
        $cleaned = preg_replace(
            [
                '/\bAIza[0-9A-Za-z_-]{20,}\b/',
                '/\bsk-[0-9A-Za-z_-]{16,}\b/',
                '/\bgh[pousr]_[0-9A-Za-z]{20,}\b/',
                '/([\'"]?(?:api[_-]?key|client[_-]?secret|password|passwd|token|secret|access_token)[\'"]?\s*(?::|=|=>)\s*)([\'"])[^\'"]{4,}\2/i',
            ],
            [
                '[redacted]',
                '[redacted]',
                '[redacted]',
                '$1$2[redacted]$2',
            ],
            $cleaned,
        ) ?? $cleaned;
        if ($redactLiterals) {
            $cleaned = preg_replace('/(=>\s*)([\'"])[^\'"]{8,}\2/', '$1$2[redacted]$2', $cleaned) ?? $cleaned;
        }

        return mb_substr($cleaned, 0, 220);
    }
}
