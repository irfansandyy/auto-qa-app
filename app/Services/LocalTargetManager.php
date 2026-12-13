<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Dedicated backend logic for the Localhost target setup flow (Hybrid: Direct Localhost + Tunnel).
 * Kept separate from the existing public/hosted TargetPolicy and project flow.
 */
class LocalTargetManager
{
    /** @var list<array{port: string, label: string, stack: string}> */
    public const PORT_PRESETS = [
        ['port' => '3000', 'label' => '3000', 'stack' => 'Next.js / React / Express'],
        ['port' => '5173', 'label' => '5173', 'stack' => 'Vite / Vue / Svelte'],
        ['port' => '8000', 'label' => '8000', 'stack' => 'Laravel / Django / FastAPI'],
        ['port' => '8080', 'label' => '8080', 'stack' => 'General / Spring / Go'],
        ['port' => '4200', 'label' => '4200', 'stack' => 'Angular'],
    ];

    /** @var list<string> */
    public const ALLOWED_HOSTS = ['localhost', '127.0.0.1'];

    /** @var array<string, string> */
    private const TUNNEL_PROVIDERS = [
        '.trycloudflare.com' => 'Cloudflare Tunnel',
        '.ngrok-free.app' => 'ngrok',
        '.ngrok-free.dev' => 'ngrok',
        '.ngrok.app' => 'ngrok',
        '.ngrok.io' => 'ngrok',
        '.loca.lt' => 'Localtunnel',
        '.lhr.life' => 'localhost.run',
        '.serveo.net' => 'Serveo',
        '.devtunnels.ms' => 'VS Code Dev Tunnels',
        '.bore.pub' => 'bore',
    ];

    public function allowAnyLoopback(): bool
    {
        return (bool) config('autoqa.allow_loopback_localhost', false);
    }

    /** @return list<string> */
    public function configuredLocalTargets(): array
    {
        return array_values(array_filter(
            config('autoqa.local_targets', []),
            fn ($item): bool => is_string($item) && trim($item) !== '',
        ));
    }

    public function isLoopbackHost(string $host): bool
    {
        $normalized = trim(strtolower($host), '[]');

        return in_array($normalized, ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * Checks whether a URL is a safe loopback origin when AUTOQA_ALLOW_LOOPBACK_LOCALHOST=true.
     * Strictly permits only HTTP/HTTPS to localhost, 127.0.0.1, or [::1] (never LAN/metadata IPs).
     */
    public function isAllowedLoopbackOrigin(string $url): bool
    {
        if (! $this->allowAnyLoopback()) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return false;
        }

        if (! $this->isLoopbackHost((string) $parts['host'])) {
            return false;
        }

        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if ($port < 1 || $port > 65535) {
                return false;
            }
        }

        return true;
    }

    /**
     * Detects whether TRACE itself appears to be running on a remote host (e.g. Azure)
     * rather than on the user's local loopback machine.
     */
    public function isRemoteDeployment(): bool
    {
        $appUrl = trim((string) config('app.url', ''));
        if ($appUrl === '') {
            return false;
        }

        if (! str_contains($appUrl, '://')) {
            $appUrl = 'https://'.$appUrl;
        }

        $host = parse_url($appUrl, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return ! $this->isLoopbackHost($host);
    }

    public function recommendedMethod(): string
    {
        if ($this->isRemoteDeployment() && ! $this->allowAnyLoopback()) {
            return 'tunnel';
        }

        return 'direct';
    }

    public function sanitizePort(string $port): string
    {
        $digits = preg_replace('/\D+/', '', trim($port)) ?? '';
        if ($digits === '') {
            return '3000';
        }

        $number = (int) $digits;
        if ($number < 1 || $number > 65535) {
            return '3000';
        }

        return (string) $number;
    }

    public function buildDirectUrl(string $scheme, string $host, string $port, string $path = ''): string
    {
        $safeScheme = strtolower(trim($scheme)) === 'https' ? 'https' : 'http';
        $safeHost = in_array(strtolower(trim($host)), self::ALLOWED_HOSTS, true)
            ? strtolower(trim($host))
            : 'localhost';
        $safePort = $this->sanitizePort($port);

        $cleanPath = trim($path);
        if ($cleanPath !== '' && ! str_starts_with($cleanPath, '/')) {
            $cleanPath = '/'.$cleanPath;
        }
        if ($cleanPath === '/') {
            $cleanPath = '';
        }

        $omitPort = ($safeScheme === 'http' && $safePort === '80') || ($safeScheme === 'https' && $safePort === '443');

        return $safeScheme.'://'.$safeHost.($omitPort ? '' : ':'.$safePort).$cleanPath;
    }

    /**
     * Parses a loopback URL into builder fields for the Direct Localhost UI.
     *
     * @return array{scheme: string, host: string, port: string, path: string}|null
     */
    public function parseDirectUrl(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = trim(strtolower((string) $parts['host']), '[]');
        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'http')) === 'https' ? 'https' : 'http';
        $port = isset($parts['port']) ? (string) $parts['port'] : ($scheme === 'https' ? '443' : '80');
        $path = (string) ($parts['path'] ?? '');
        if ($path === '/') {
            $path = '';
        }
        if (! empty($parts['query'])) {
            $path .= '?'.$parts['query'];
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'path' => $path,
        ];
    }

    public function detectTunnelProvider(string $url): ?string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $lower = strtolower($host);
        foreach (self::TUNNEL_PROVIDERS as $suffix => $label) {
            if (str_ends_with($lower, $suffix)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Generates copy-pasteable 1-line tunnel commands for exposing a local server to remote TRACE (e.g. Azure).
     *
     * @return list<array{id: string, name: string, note: string, command: string}>
     */
    public function tunnelCommands(string $port, string $host = 'localhost', string $scheme = 'http'): array
    {
        $safePort = $this->sanitizePort($port);
        $safeHost = in_array(strtolower(trim($host)), self::ALLOWED_HOSTS, true) ? strtolower(trim($host)) : 'localhost';
        $safeScheme = strtolower(trim($scheme)) === 'https' ? 'https' : 'http';
        $localOrigin = $safeScheme.'://'.$safeHost.':'.$safePort;

        return [
            [
                'id' => 'cloudflared',
                'name' => 'Cloudflare Tunnel',
                'note' => __('ui.localhost_mode.tunnel_cloudflared_note'),
                'command' => "cloudflared tunnel --url {$localOrigin}",
            ],
            [
                'id' => 'ngrok',
                'name' => 'ngrok',
                'note' => __('ui.localhost_mode.tunnel_ngrok_note'),
                'command' => $safeScheme === 'https'
                    ? "ngrok http {$localOrigin}"
                    : "ngrok http {$safePort}",
            ],
            [
                'id' => 'localtunnel',
                'name' => 'Localtunnel (npx)',
                'note' => __('ui.localhost_mode.tunnel_localtunnel_note'),
                'command' => "npx localtunnel --port {$safePort}",
            ],
        ];
    }

    /**
     * Validates and resolves a Localhost-mode submission into the canonical project attributes
     * without altering how existing public/hosted projects are stored or executed.
     *
     * @return array{website_url: string, target_mode: 'local'|'public'}
     */
    public function resolveSubmission(string $method, string $directUrl, string $tunnelUrl, TargetPolicy $targets): array
    {
        if ($method === 'tunnel') {
            $url = trim($tunnelUrl);
            if ($url === '') {
                throw new InvalidArgumentException(__('ui.localhost_mode.tunnel_url_required'));
            }

            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $this->isLoopbackHost($host)) {
                throw new InvalidArgumentException(__('ui.localhost_mode.tunnel_url_not_loopback'));
            }

            $targets->assertAllowed($url, 'public');

            return [
                'website_url' => $url,
                'target_mode' => 'public',
            ];
        }

        $url = trim($directUrl);
        $targets->assertAllowed($url, 'local');

        return [
            'website_url' => $url,
            'target_mode' => 'local',
        ];
    }

    /**
     * Safely probes whether the configured local or tunnel URL is currently reachable.
     * Enforces TargetPolicy BEFORE issuing any outbound HTTP call to preserve SSRF defenses.
     *
     * @return array{ok: bool, tone: 'success'|'warning'|'error', status: ?int, latency_ms: ?int, provider: ?string, message: string, hint: ?string}
     */
    public function probe(string $method, string $url, TargetPolicy $targets): array
    {
        $cleanUrl = trim($url);
        $policyMode = $method === 'tunnel' ? 'public' : 'local';

        if ($cleanUrl === '') {
            return [
                'ok' => false,
                'tone' => 'error',
                'status' => null,
                'latency_ms' => null,
                'provider' => null,
                'message' => $method === 'tunnel'
                    ? __('ui.localhost_mode.tunnel_url_required')
                    : __('ui.localhost_mode.direct_url_required'),
                'hint' => null,
            ];
        }

        if ($method === 'tunnel') {
            $host = parse_url($cleanUrl, PHP_URL_HOST);
            if (is_string($host) && $this->isLoopbackHost($host)) {
                return [
                    'ok' => false,
                    'tone' => 'warning',
                    'status' => null,
                    'latency_ms' => null,
                    'provider' => null,
                    'message' => __('ui.localhost_mode.tunnel_url_not_loopback'),
                    'hint' => __('ui.localhost_mode.tunnel_paste_hint'),
                ];
            }
        }

        try {
            $targets->assertAllowed($cleanUrl, $policyMode);
        } catch (InvalidArgumentException $exception) {
            return [
                'ok' => false,
                'tone' => 'warning',
                'status' => null,
                'latency_ms' => null,
                'provider' => $method === 'tunnel' ? $this->detectTunnelProvider($cleanUrl) : null,
                'message' => $exception->getMessage(),
                'hint' => $method === 'direct'
                    ? ($this->isRemoteDeployment()
                        ? __('ui.localhost_mode.remote_switch_tunnel_hint')
                        : __('ui.localhost_mode.enable_loopback_env_hint', ['origin' => $this->safeOrigin($cleanUrl)]))
                    : null,
            ];
        }

        $provider = $method === 'tunnel' ? $this->detectTunnelProvider($cleanUrl) : null;
        $started = microtime(true);

        try {
            $response = Http::withOptions(['proxy' => ''])
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(5)
                ->withHeaders(['User-Agent' => 'TRACE-Localhost-Probe/1.0'])
                ->get($cleanUrl);

            $latency = (int) round((microtime(true) - $started) * 1000);
            $status = $response->status();
            $reachable = $status >= 200 && $status < 500;

            return [
                'ok' => $reachable,
                'tone' => $reachable ? 'success' : 'warning',
                'status' => $status,
                'latency_ms' => $latency,
                'provider' => $provider,
                'message' => $reachable
                    ? __('ui.localhost_mode.probe_reachable', ['status' => $status, 'ms' => $latency])
                    : __('ui.localhost_mode.probe_server_error', ['status' => $status]),
                'hint' => $provider !== null
                    ? __('ui.localhost_mode.probe_tunnel_detected', ['provider' => $provider])
                    : null,
            ];
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'tone' => 'error',
                'status' => null,
                'latency_ms' => null,
                'provider' => $provider,
                'message' => $method === 'tunnel'
                    ? __('ui.localhost_mode.probe_tunnel_unreachable')
                    : __('ui.localhost_mode.probe_direct_unreachable'),
                'hint' => $method === 'direct' && $this->isRemoteDeployment()
                    ? __('ui.localhost_mode.remote_switch_tunnel_hint')
                    : __('ui.localhost_mode.probe_start_server_hint'),
            ];
        } catch (Throwable) {
            return [
                'ok' => false,
                'tone' => 'error',
                'status' => null,
                'latency_ms' => null,
                'provider' => $provider,
                'message' => __('ui.localhost_mode.probe_failed'),
                'hint' => null,
            ];
        }
    }

    private function safeOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $url;
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower((string) $parts['scheme']).'://'.strtolower((string) $parts['host']).$port;
    }
}
