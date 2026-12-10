<?php

declare(strict_types=1);

/**
 * Self-contained HTTP smoke-check helper executed INSIDE the isolated
 * autoqa-sandbox Docker container (--network none). Boots PHP's built-in
 * server on a container-private ephemeral loopback port, inspects requested
 * paths and security headers, terminates the server, and emits JSON.
 */
$workspace = '/workspace';
$docRoot = is_dir($workspace.'/public') ? $workspace.'/public' : $workspace;

$rawPaths = array_slice($argv, 1, 8);
$paths = [];
foreach ($rawPaths as $raw) {
    if (! is_string($raw)) {
        continue;
    }
    $path = trim($raw);
    if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '..')) {
        continue;
    }
    $paths[] = $path;
}
if ($paths === []) {
    $paths = ['/'];
}

$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! is_resource($socket)) {
    echo json_encode([
        'ok' => false,
        'responses' => [],
        'error' => 'Could not allocate loopback port inside sandbox container.',
    ]);
    exit(0);
}
$name = (string) stream_socket_get_name($socket, false);
fclose($socket);
$parts = explode(':', $name);
$port = (int) end($parts);
if ($port < 1024 || $port > 65535) {
    $port = 18080;
}

$origin = 'http://127.0.0.1:'.$port;
$env = $_ENV + $_SERVER;
$env['APP_URL'] = $origin;
$cleanEnv = [];
foreach ($env as $key => $value) {
    if (is_string($key) && (is_string($value) || is_numeric($value))) {
        $cleanEnv[$key] = (string) $value;
    }
}

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w'],
];
$proc = @proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $docRoot],
    $descriptors,
    $pipes,
    $workspace,
    $cleanEnv,
);
if (! is_resource($proc)) {
    echo json_encode([
        'ok' => false,
        'responses' => [],
        'error' => 'Failed to start PHP server inside sandbox container.',
    ]);
    exit(0);
}

$allowHeaders = [
    'content-type',
    'strict-transport-security',
    'content-security-policy',
    'x-content-type-options',
    'x-frame-options',
    'referrer-policy',
    'permissions-policy',
];

$responses = [];
$bootError = null;
try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $pe, $ps, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        $status = proc_get_status($proc);
        if (! ($status['running'] ?? false)) {
            break;
        }
        usleep(150_000);
    }

    if (! $ready) {
        $bootError = 'Sandboxed HTTP preview server failed to start.';
    } else {
        foreach ($paths as $path) {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 8,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'header' => "User-Agent: TRACE-Sandbox-Check/1.0\r\nConnection: close\r\n",
                ],
            ]);
            $http_response_header = [];
            $body = @file_get_contents($origin.$path, false, $context);
            $rawHeaders = is_array($http_response_header ?? null) ? $http_response_header : [];

            if ($body === false && $rawHeaders === []) {
                $responses[] = [
                    'path' => $path,
                    'status' => null,
                    'headers' => [],
                    'title' => null,
                    'body_excerpt' => '',
                    'error' => 'Request failed inside sandbox container.',
                ];

                continue;
            }

            $statusCode = null;
            $headerMap = [];
            foreach ($rawHeaders as $line) {
                if (! is_string($line)) {
                    continue;
                }
                if ($statusCode === null && preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m) === 1) {
                    $statusCode = (int) $m[1];

                    continue;
                }
                $colon = strpos($line, ':');
                if ($colon === false) {
                    continue;
                }
                $hName = strtolower(trim(substr($line, 0, $colon)));
                $hVal = trim(substr($line, $colon + 1));
                if (in_array($hName, $allowHeaders, true) && $hVal !== '') {
                    $headerMap[$hName] = mb_substr($hVal, 0, 300);
                }
            }

            $bodyStr = is_string($body) ? $body : '';
            $title = null;
            if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $bodyStr, $titleMatch) === 1) {
                $title = trim((string) preg_replace('/\s+/', ' ', strip_tags($titleMatch[1])));
            }
            $excerpt = mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($bodyStr))), 0, 400);

            $responses[] = [
                'path' => $path,
                'status' => $statusCode,
                'headers' => $headerMap,
                'title' => $title !== '' ? $title : null,
                'body_excerpt' => $excerpt,
                'error' => null,
            ];
        }
    }
} finally {
    @proc_terminate($proc);
    usleep(100_000);
    $status = proc_get_status($proc);
    if ($status['running'] ?? false) {
        @proc_terminate($proc, 9);
    }
    @proc_close($proc);
}

$ok = $bootError === null && $responses !== [];
foreach ($responses as $row) {
    if (! is_int($row['status']) || $row['status'] < 200 || $row['status'] >= 400) {
        $ok = false;
        break;
    }
}

echo json_encode([
    'ok' => $ok,
    'responses' => $responses,
    'error' => $bootError,
], JSON_UNESCAPED_SLASHES);
