<?php

namespace Tests\Unit;

use App\Services\WebsiteReview;
use Tests\TestCase;

class WebsiteReviewTest extends TestCase
{
    private const URL = 'https://shop.example.test/';

    public function test_reviews_are_disabled_for_sectors_that_were_not_selected(): void
    {
        $review = $this->summarize($this->observation(), 'public', ['backend']);

        $this->assertSame('disabled', $review['frontend']['status']);
        $this->assertSame('disabled', $review['hardening']['status']);
        $this->assertSame('disabled', $review['performance']['status']);
        $this->assertSame([], $review['findings']);
    }

    public function test_missing_observations_are_reported_as_unavailable(): void
    {
        $review = $this->summarize([], 'public', ['ui', 'security', 'performance']);

        $this->assertSame('unavailable', $review['frontend']['status']);
        $this->assertSame('unavailable', $review['hardening']['status']);
        $this->assertSame(['status' => 'unavailable', 'metrics' => []], $review['performance']);
        $this->assertSame([], $review['findings']);
    }

    public function test_only_desktop_and_mobile_viewports_are_kept(): void
    {
        $review = $this->summarize($this->observation(viewports: [
            'desktop' => ['width' => 1280],
            'mobile' => ['width' => 390],
            'tablet' => ['width' => 820],
        ]), 'public', ['ui']);

        $this->assertSame('reviewed', $review['frontend']['status']);
        $this->assertSame(['desktop', 'mobile'], array_keys($review['frontend']['viewports']));
    }

    public function test_frontend_observations_become_findings_in_their_sector(): void
    {
        $review = $this->summarize($this->observation(frontend: [
            ['code' => 'horizontal_overflow', 'count' => 37, 'viewport' => 'mobile'],
            ['code' => 'missing_image_alt', 'count' => 2, 'viewport' => 'desktop'],
        ]), 'public', ['ui', 'ux'], 'evidence/page.png');

        $this->assertCount(2, $review['findings']);
        [$overflow, $alt] = $review['findings'];

        $this->assertSame('Content overflows horizontally', $overflow['title']);
        $this->assertSame('37 px of horizontal overflow.', $overflow['actual']);
        $this->assertSame('observed', $overflow['status']);
        $this->assertSame('medium', $overflow['severity']);
        $this->assertSame('ui', $overflow['evidence']['sector']);
        $this->assertSame('mobile', $overflow['evidence']['viewport']);
        $this->assertSame(self::URL, $overflow['evidence']['url']);
        $this->assertSame('evidence/page.png', $overflow['evidence']['artifact']);
        $this->assertIsArray($overflow['evidence']['references']);

        $this->assertSame('Images have no text alternative attribute', $alt['title']);
        $this->assertSame('2 matching observation(s).', $alt['actual']);
        $this->assertSame('ux', $alt['evidence']['sector']);
    }

    public function test_frontend_findings_outside_the_selected_sectors_are_skipped(): void
    {
        $review = $this->summarize($this->observation(frontend: [
            ['code' => 'horizontal_overflow', 'count' => 10],
            ['code' => 'missing_image_alt', 'count' => 2],
        ]), 'public', ['ui']);

        $this->assertSame(['horizontal_overflow'], array_column(array_column($review['findings'], 'evidence'), 'code'));
    }

    public function test_unknown_or_empty_frontend_observations_are_ignored(): void
    {
        $review = $this->summarize($this->observation(frontend: [
            ['code' => 'not_a_real_check', 'count' => 4],
            ['code' => 'missing_page_title', 'count' => 0],
            ['code' => 'missing_viewport', 'count' => '3'],
            ['count' => 1],
        ]), 'public', ['ui', 'ux']);

        $this->assertSame([], $review['findings']);
    }

    public function test_dom_samples_are_limited_and_unknown_viewports_are_dropped(): void
    {
        $review = $this->summarize($this->observation(frontend: [
            ['code' => 'unnamed_buttons', 'count' => 9, 'viewport' => 'tablet', 'samples' => range(1, 9)],
        ]), 'public', ['ux']);

        $evidence = $review['findings'][0]['evidence'];
        $this->assertSame([1, 2, 3, 4, 5], $evidence['dom_samples']);
        $this->assertArrayNotHasKey('viewport', $evidence);
        $this->assertArrayNotHasKey('artifact', $evidence);
    }

    public function test_missing_security_headers_become_low_severity_recommendations(): void
    {
        $review = $this->summarize($this->observation(
            hardening: ['https' => true, 'hsts' => false, 'nosniff' => false, 'csp' => true, 'frame_restriction' => false],
            headers: ['content-security-policy' => "default-src 'self'"],
        ), 'public', ['security']);

        $this->assertSame('reviewed', $review['hardening']['status']);
        $this->assertSame(['hsts', 'nosniff', 'frame_restriction'], array_column(array_column($review['findings'], 'evidence'), 'code'));

        foreach ($review['findings'] as $finding) {
            $this->assertSame('low', $finding['severity']);
            $this->assertSame('recommendation', $finding['status']);
            $this->assertSame('security', $finding['evidence']['sector']);
        }

        $this->assertSame(['strict-transport-security' => 'missing'], $review['findings'][0]['evidence']['observed_headers']);
        $this->assertSame([
            'x-frame-options' => 'missing',
            'content-security-policy' => "default-src 'self'",
        ], $review['findings'][2]['evidence']['observed_headers']);
    }

    public function test_plain_http_is_reported_for_public_sites_only(): void
    {
        $signals = ['https' => false, 'hsts' => false, 'nosniff' => true, 'csp' => true, 'frame_restriction' => true];

        $public = $this->summarize($this->observation(hardening: $signals), 'public', ['security']);
        $local = $this->summarize($this->observation(hardening: $signals), 'local', ['security']);

        $this->assertSame(['https'], array_column(array_column($public['findings'], 'evidence'), 'code'), 'HSTS is not expected without HTTPS.');
        $this->assertSame('medium', $public['findings'][0]['severity']);
        $this->assertSame([], $local['findings']);
    }

    public function test_hardening_signals_are_limited_to_known_checks(): void
    {
        $review = $this->summarize($this->observation(
            hardening: ['https' => true, 'hsts' => true, 'nosniff' => true, 'csp' => true, 'frame_restriction' => true, 'unexpected' => false],
        ), 'public', ['security']);

        $this->assertArrayNotHasKey('unexpected', $review['hardening']['signals']);
        $this->assertSame([], $review['findings']);
    }

    public function test_performance_within_budget_is_reviewed_without_findings(): void
    {
        $metrics = ['response_start_ms' => 120, 'dom_content_loaded_ms' => 900, 'resource_count' => 40, 'measured_transfer_bytes' => 500_000];

        $review = $this->summarize($this->observation(performance: $metrics), 'public', ['performance']);

        $this->assertSame(['status' => 'reviewed', 'metrics' => $metrics], $review['performance']);
        $this->assertSame([], $review['findings']);
    }

    public function test_metrics_over_budget_are_reported_with_units(): void
    {
        $review = $this->summarize($this->observation(performance: [
            'response_start_ms' => 1200,
            'dom_content_loaded_ms' => 900,
            'resource_count' => 140,
            'measured_transfer_bytes' => 2_000_000,
        ]), 'public', ['performance']);

        $evidence = array_column($review['findings'], 'evidence');
        $this->assertSame(['response_start_ms', 'resource_count', 'measured_transfer_bytes'], array_column($evidence, 'code'));
        $this->assertSame(['1200 ms', '140', '2000000 bytes'], array_column($evidence, 'measured_value'));
        $this->assertSame(['800 ms', '100', '1500000 bytes'], array_column($evidence, 'budget_value'));
        $this->assertSame('The browser measured 1200 ms during this page load.', $review['findings'][0]['actual']);
        $this->assertSame('recommendation', $review['findings'][0]['status']);
    }

    public function test_invalid_or_missing_metrics_make_the_review_partial(): void
    {
        $review = $this->summarize($this->observation(performance: [
            'response_start_ms' => 300,
            'dom_content_loaded_ms' => -1,
            'resource_count' => '20',
        ]), 'public', ['performance']);

        $this->assertSame(['status' => 'partial', 'metrics' => ['response_start_ms' => 300]], $review['performance']);
    }

    private function summarize(array $observation, string $mode, array $sectors, ?string $screenshot = null): array
    {
        return app(WebsiteReview::class)->summarize($observation, $mode, $screenshot, $sectors);
    }

    private function observation(array $frontend = [], ?array $viewports = null, ?array $hardening = null, ?array $headers = null, ?array $performance = null): array
    {
        return array_filter([
            'snapshot' => ['url' => self::URL],
            'frontend' => ['viewports' => $viewports ?? ['desktop' => [], 'mobile' => []], 'findings' => $frontend],
            'hardening' => $hardening,
            'hardening_headers' => $headers,
            'performance' => $performance,
        ], fn ($value): bool => $value !== null);
    }
}
