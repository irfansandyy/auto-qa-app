#!/usr/bin/env node
/**
 * Universal zero-dependency HTTP smoke checker executed inside the isolated
 * autoqa-sandbox container (--network none) or local sandbox workspace.
 *
 * Auto-detects the workspace stack and boots it on a private ephemeral
 * 127.0.0.1 port:
 *   1. PHP / Laravel / Symfony / WordPress (artisan, public/index.php, index.php)
 *   2. Built static SPA/SSG output or Plain HTML/CSS/JS (dist/, build/, out/, index.html)
 *   3. Node / Vite / React / Next.js / Nuxt / SvelteKit / Astro / Express / Fastify
 *   4. Python / Django (manage.py)
 *
 * Probes 1..8 requested relative paths, collects HTTP status, allowlisted
 * security headers, <title>, and text excerpt, shuts down cleanly, and prints JSON.
 */

import http from 'node:http';
import net from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';

const WORKSPACE = process.env.AUTOQA_SANDBOX_WORKSPACE || process.cwd();
const ALLOW_HEADERS = new Set([
  'content-type',
  'strict-transport-security',
  'content-security-policy',
  'x-content-type-options',
  'x-frame-options',
  'referrer-policy',
  'permissions-policy',
]);

const MIME_TYPES = {
  '.html': 'text/html; charset=utf-8',
  '.htm': 'text/html; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.mjs': 'application/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.webp': 'image/webp',
  '.ico': 'image/x-icon',
  '.txt': 'text/plain; charset=utf-8',
  '.xml': 'application/xml; charset=utf-8',
  '.webmanifest': 'application/manifest+json',
};

function sanitizePaths(args) {
  const out = [];
  for (const raw of args.slice(0, 8)) {
    if (typeof raw !== 'string') continue;
    const p = raw.trim();
    if (!p || !p.startsWith('/') || p.startsWith('//') || p.includes('..')) continue;
    out.push(p);
  }
  return out.length > 0 ? out : ['/'];
}

function exists(rel) {
  try {
    return fs.statSync(path.join(WORKSPACE, rel)).isFile();
  } catch {
    return false;
  }
}

function readPackageJson() {
  if (!exists('package.json')) return null;
  try {
    const parsed = JSON.parse(fs.readFileSync(path.join(WORKSPACE, 'package.json'), 'utf8'));
    return parsed && typeof parsed === 'object' ? parsed : null;
  } catch {
    return null;
  }
}

function findFreePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.unref();
    server.on('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const addr = server.address();
      const port = typeof addr === 'object' && addr ? addr.port : 18080;
      server.close(() => resolve(port));
    });
  });
}

function startStaticServer(docRoot, port) {
  const resolvedRoot = path.resolve(docRoot);
  const hasRootIndex = fs.existsSync(path.join(resolvedRoot, 'index.html'));
  const server = http.createServer((req, res) => {
    const reqUrl = new URL(req.url || '/', `http://127.0.0.1:${port}`);
    let pathname = decodeURIComponent(reqUrl.pathname);
    if (pathname.endsWith('/')) pathname += 'index.html';
    let target = path.resolve(resolvedRoot, pathname.replace(/^\/+/, ''));
    if (!target.startsWith(resolvedRoot)) {
      res.writeHead(403, { 'content-type': 'text/plain' });
      res.end('Forbidden');
      return;
    }
    if (!fs.existsSync(target) || fs.statSync(target).isDirectory()) {
      if (fs.existsSync(`${target}.html`)) {
        target = `${target}.html`;
      } else if (fs.existsSync(path.join(target, 'index.html'))) {
        target = path.join(target, 'index.html');
      } else if (hasRootIndex && !path.extname(pathname)) {
        target = path.join(resolvedRoot, 'index.html');
      } else {
        res.writeHead(404, { 'content-type': 'text/plain' });
        res.end('Not Found');
        return;
      }
    }
    const ext = path.extname(target).toLowerCase();
    res.writeHead(200, { 'content-type': MIME_TYPES[ext] || 'application/octet-stream' });
    fs.createReadStream(target).pipe(res);
  });
  return new Promise((resolve, reject) => {
    server.on('error', reject);
    server.listen(port, '127.0.0.1', () => resolve({
      stop: () => new Promise((done) => server.close(() => done())),
    }));
  });
}

function waitForPort(port, proc, maxAttempts = 50) {
  return new Promise((resolve) => {
    let attempts = 0;
    const check = () => {
      if (proc && proc.exitCode !== null) {
        resolve(false);
        return;
      }
      const sock = net.createConnection({ host: '127.0.0.1', port });
      sock.setTimeout(250);
      sock.once('connect', () => {
        sock.destroy();
        resolve(true);
      });
      const retry = () => {
        sock.destroy();
        attempts += 1;
        if (attempts >= maxAttempts) {
          resolve(false);
          return;
        }
        setTimeout(check, 200);
      };
      sock.once('error', retry);
      sock.once('timeout', retry);
    };
    check();
  });
}

function fetchPath(port, targetPath) {
  return new Promise((resolve) => {
    const req = http.request({
      host: '127.0.0.1',
      port,
      path: targetPath,
      method: 'GET',
      headers: { 'user-agent': 'TRACE-Sandbox-Check/1.0', connection: 'close' },
      timeout: 8000,
    }, (res) => {
      const chunks = [];
      let bytes = 0;
      res.on('data', (chunk) => {
        if (bytes < 131_072) {
          chunks.push(chunk);
          bytes += chunk.length;
        }
      });
      res.on('end', () => {
        const body = Buffer.concat(chunks).toString('utf8');
        const headers = {};
        for (const [k, v] of Object.entries(res.headers)) {
          const lower = k.toLowerCase();
          if (!ALLOW_HEADERS.has(lower)) continue;
          const val = Array.isArray(v) ? v.join(', ') : String(v ?? '');
          if (val.trim()) headers[lower] = val.trim().slice(0, 300);
        }
        const titleMatch = body.match(/<title[^>]*>([\s\S]*?)<\/title>/i);
        const title = titleMatch ? titleMatch[1].replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim() || null : null;
        const excerpt = body.replace(/<script[\s\S]*?<\/script>/gi, ' ')
          .replace(/<style[\s\S]*?<\/style>/gi, ' ')
          .replace(/<[^>]+>/g, ' ')
          .replace(/\s+/g, ' ')
          .trim()
          .slice(0, 400);
        resolve({
          path: targetPath,
          status: res.statusCode ?? null,
          headers,
          title,
          body_excerpt: excerpt,
          error: null,
        });
      });
    });
    req.on('timeout', () => {
      req.destroy(new Error('HTTP smoke check request timed out.'));
    });
    req.on('error', (err) => {
      resolve({
        path: targetPath,
        status: null,
        headers: {},
        title: null,
        body_excerpt: '',
        error: String(err?.message || 'Request failed inside sandbox container.').slice(0, 240),
      });
    });
    req.end();
  });
}

async function detectAndBoot(port) {
  const pkg = readPackageJson();
  const scripts = pkg && typeof pkg.scripts === 'object' && pkg.scripts ? pkg.scripts : {};
  const phpBinary = process.env.AUTOQA_PHP_BINARY || 'php';

  // 1. PHP / Laravel / Symfony / WordPress
  if (exists('artisan') || exists('public/index.php') || exists('index.php')) {
    const docRoot = exists('public/index.php') ? path.join(WORKSPACE, 'public') : WORKSPACE;
    const proc = spawn(phpBinary, ['-S', `127.0.0.1:${port}`, '-t', docRoot], {
      cwd: WORKSPACE,
      env: { ...process.env, APP_URL: `http://127.0.0.1:${port}` },
      stdio: 'ignore',
    });
    const ok = await waitForPort(port, proc, 40);
    return { runtime: 'php_builtin', ready: ok, stop: () => killChild(proc), hint: null };
  }

  // 2. Built static output or Plain HTML/CSS/JS (prefer direct static server when no server start script)
  const staticCandidates = ['dist', 'build', 'out', 'public', '.'];
  const hasServerStart = typeof scripts.start === 'string' && !/\bvite\b/i.test(scripts.start);
  if (!hasServerStart) {
    for (const dir of staticCandidates) {
      if (exists(dir === '.' ? 'index.html' : `${dir}/index.html`)) {
        const srv = await startStaticServer(path.join(WORKSPACE, dir), port);
        return { runtime: 'static_html', ready: true, stop: srv.stop, hint: null };
      }
    }
  }

  // 3. Node / Next.js / Nuxt / SvelteKit / Vite preview / Express / Fastify
  if (pkg) {
    const hasNodeModules = fs.existsSync(path.join(WORKSPACE, 'node_modules'));
    if (!hasNodeModules && (scripts.preview || scripts.start)) {
      return {
        runtime: 'node',
        ready: false,
        stop: async () => {},
        hint: 'node_modules/ is not installed yet. Run npm ci / pnpm install / yarn install (and build if applicable) via sandbox_exec before sandbox_http_check.',
      };
    }
    const env = {
      ...process.env,
      PORT: String(port),
      HOST: '127.0.0.1',
      HOSTNAME: '127.0.0.1',
      NODE_ENV: 'production',
    };
    if (typeof scripts.preview === 'string') {
      const proc = spawn('npm', ['run', 'preview', '--', '--host', '127.0.0.1', '--port', String(port)], {
        cwd: WORKSPACE,
        env,
        stdio: 'ignore',
      });
      const ok = await waitForPort(port, proc, 50);
      return {
        runtime: 'node_preview',
        ready: ok,
        stop: () => killChild(proc),
        hint: ok ? null : 'Preview server failed to boot — run `npm run build` via sandbox_exec before calling sandbox_http_check.',
      };
    }
    if (typeof scripts.start === 'string') {
      const proc = spawn('npm', ['run', 'start'], {
        cwd: WORKSPACE,
        env,
        stdio: 'ignore',
      });
      const ok = await waitForPort(port, proc, 60);
      return {
        runtime: 'node_start',
        ready: ok,
        stop: () => killChild(proc),
        hint: ok ? null : 'Server failed to boot via `npm run start` — ensure `npm run build` succeeded (for Next.js/Nuxt/SSR apps) and that the server listens on process.env.PORT.',
      };
    }
    for (const entry of ['server.js', 'server.mjs', 'app.js', 'index.js']) {
      if (exists(entry)) {
        const proc = spawn(process.execPath, [entry], { cwd: WORKSPACE, env, stdio: 'ignore' });
        const ok = await waitForPort(port, proc, 40);
        return { runtime: 'node_start', ready: ok, stop: () => killChild(proc), hint: null };
      }
    }
  }

  // 4. Fallback static HTML root (even if package.json had a start script that wasn't used)
  for (const dir of staticCandidates) {
    if (exists(dir === '.' ? 'index.html' : `${dir}/index.html`)) {
      const srv = await startStaticServer(path.join(WORKSPACE, dir), port);
      return { runtime: 'static_html', ready: true, stop: srv.stop, hint: null };
    }
  }

  // 5. Python / Django
  if (exists('manage.py')) {
    const proc = spawn('python3', ['manage.py', 'runserver', `127.0.0.1:${port}`, '--noreload'], {
      cwd: WORKSPACE,
      env: process.env,
      stdio: 'ignore',
    });
    const ok = await waitForPort(port, proc, 45);
    return { runtime: 'python_wsgi', ready: ok, stop: () => killChild(proc), hint: null };
  }

  return {
    runtime: 'unknown',
    ready: false,
    stop: async () => {},
    hint: 'No recognized HTTP entrypoint (index.html, public/index.php, package.json start/preview, or manage.py) was found in the workspace.',
  };
}

function killChild(proc) {
  return new Promise((resolve) => {
    if (!proc || proc.exitCode !== null) {
      resolve();
      return;
    }
    proc.once('exit', () => resolve());
    try { proc.kill('SIGTERM'); } catch {}
    setTimeout(() => {
      try { if (proc.exitCode === null) proc.kill('SIGKILL'); } catch {}
      resolve();
    }, 800);
  });
}

async function main() {
  const paths = sanitizePaths(process.argv.slice(2));
  const port = await findFreePort();
  const booted = await detectAndBoot(port);
  const responses = [];
  let error = null;

  try {
    if (!booted.ready) {
      error = booted.hint || `Sandboxed HTTP preview server (${booted.runtime}) failed to start.`;
    } else {
      for (const p of paths) {
        responses.push(await fetchPath(port, p));
      }
    }
  } finally {
    await booted.stop();
  }

  const ok = error === null
    && responses.length > 0
    && responses.every((r) => typeof r.status === 'number' && r.status >= 200 && r.status < 400);

  process.stdout.write(JSON.stringify({
    ok,
    runtime: booted.runtime,
    responses,
    error,
    ...(booted.hint && !ok ? { hint: booted.hint } : {}),
  }));
}

main().catch((err) => {
  process.stdout.write(JSON.stringify({
    ok: false,
    runtime: 'error',
    responses: [],
    error: String(err?.message || err).slice(0, 240),
  }));
});
