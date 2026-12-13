const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { _electron: electron } = require('playwright-core');

const DESKTOP_ROOT = path.resolve(__dirname, '..', '..');

const TINY_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
    'base64'
);

function createMockServer() {
    let uploadedBytes = 0;
    const validSessionId = 'trace-session-12345';

    const server = http.createServer((req, res) => {
        const reqUrl = new URL(req.url, 'http://127.0.0.1');
        const cookieHeader = req.headers.cookie || '';
        const isLoggedIn = cookieHeader.includes(`trace_session=${validSessionId}`);

        if (reqUrl.pathname === '/up') {
            res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
            res.end('OK');
            return;
        }

        if (reqUrl.pathname === '/' && !isLoggedIn) {
            res.writeHead(302, { Location: '/login' });
            res.end();
            return;
        }

        if (reqUrl.pathname === '/login' && req.method === 'GET') {
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end(`<!doctype html>
<html>
<head><title>Login — TRACE Mock</title></head>
<body>
  <h1 id="page-title">Masuk TRACE</h1>
  <form method="POST" action="/login">
    <input id="email" name="email" value="qa@example.com">
    <button id="btn-login" type="submit">Masuk</button>
  </form>
</body>
</html>`);
            return;
        }

        if (reqUrl.pathname === '/login' && req.method === 'POST') {
            res.writeHead(302, {
                'Set-Cookie': `trace_session=${validSessionId}; Path=/; Max-Age=3600; HttpOnly; SameSite=Lax`,
                Location: '/dashboard',
            });
            res.end();
            return;
        }

        if (reqUrl.pathname === '/logout' && req.method === 'POST') {
            res.writeHead(302, {
                'Set-Cookie': 'trace_session=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax',
                Location: '/login',
            });
            res.end();
            return;
        }

        if (reqUrl.pathname === '/dashboard' || reqUrl.pathname === '/') {
            if (!isLoggedIn) {
                res.writeHead(302, { Location: '/login' });
                res.end();
                return;
            }
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end(`<!doctype html>
<html>
<head><title>Dashboard — TRACE Mock</title></head>
<body>
  <h1 id="page-title">Dashboard Terautentikasi</h1>
  <a id="link-evidence" href="/runs/1/evidence/browser-shot.png" target="_blank" rel="noopener noreferrer">Lihat Screenshot</a>
  <a id="link-report" href="/runs/1/report.md">Unduh Laporan</a>
  <a id="link-guided" href="/runs/1/guided-trace">Unduh Diagnostik</a>
  <a id="link-zip" href="/runs/1/evidence/browser-trace-1.zip">Unduh Trace ZIP</a>

  <button id="btn-copy" type="button">Salin Tautan</button>
  <div id="copy-status"></div>

  <button id="btn-geo" type="button">Cek Lokasi</button>
  <div id="geo-status"></div>

  <button id="btn-confirm" type="button">Konfirmasi PR</button>
  <div id="confirm-status"></div>
  <input id="after-confirm-input" type="text" placeholder="Ketik di sini">

  <form id="photo-form" method="POST" action="/settings/profile-photo" enctype="multipart/form-data">
    <input id="profile-photo" name="profile_photo" type="file" accept="image/jpeg,image/png,image/webp">
    <button id="btn-upload" type="submit">Unggah Foto</button>
  </form>

  <form method="POST" action="/logout">
    <button id="btn-logout" type="submit">Keluar</button>
  </form>

  <script>
    document.getElementById('btn-copy').addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText('https://github.com/irfansandyy/auto-qa-app/pull/1');
        document.getElementById('copy-status').textContent = 'COPIED';
      } catch (e) {
        document.getElementById('copy-status').textContent = 'FAILED:' + e.message;
      }
    });

    document.getElementById('btn-geo').addEventListener('click', () => {
      navigator.geolocation.getCurrentPosition(
        () => { document.getElementById('geo-status').textContent = 'ALLOWED'; },
        () => { document.getElementById('geo-status').textContent = 'DENIED'; }
      );
    });

    document.getElementById('btn-confirm').addEventListener('click', () => {
      const ok = window.confirm('Buat Pull Request sekarang?');
      document.getElementById('confirm-status').textContent = ok ? 'CONFIRMED' : 'CANCELLED';
    });
  </script>
</body>
</html>`);
            return;
        }

        if (reqUrl.pathname === '/runs/1/evidence/browser-shot.png') {
            if (!isLoggedIn) {
                res.writeHead(403, { 'Content-Type': 'text/plain' });
                res.end('Forbidden');
                return;
            }
            res.writeHead(200, {
                'Content-Type': 'image/png',
                'Content-Disposition': 'inline; filename="browser-shot.png"',
            });
            res.end(TINY_PNG);
            return;
        }

        if (reqUrl.pathname === '/runs/1/report.md') {
            if (!isLoggedIn) { res.writeHead(403); res.end(); return; }
            res.writeHead(200, {
                'Content-Type': 'text/markdown; charset=UTF-8',
                'Content-Disposition': 'attachment; filename="qa-run-1.md"',
            });
            res.end('# Laporan QA Run #1\n\nSemua pemeriksaan selesai.\n');
            return;
        }

        if (reqUrl.pathname === '/runs/1/guided-trace') {
            if (!isLoggedIn) { res.writeHead(403); res.end(); return; }
            res.writeHead(200, {
                'Content-Type': 'application/json',
                'Content-Disposition': 'attachment; filename="guided-run-1-trace.json"',
            });
            res.end(JSON.stringify({ run: 1, steps: [], events: [] }));
            return;
        }

        if (reqUrl.pathname === '/runs/1/evidence/browser-trace-1.zip') {
            if (!isLoggedIn) { res.writeHead(403); res.end(); return; }
            const payload = Buffer.from('PK\x05\x06' + '\x00'.repeat(18), 'binary');
            res.writeHead(200, {
                'Content-Type': 'application/zip',
                'Content-Length': String(payload.length),
                'Content-Disposition': 'attachment; filename="browser-trace-1.zip"',
            });
            res.end(payload);
            return;
        }

        if (reqUrl.pathname === '/settings/profile-photo' && req.method === 'POST') {
            const chunks = [];
            req.on('data', (chunk) => chunks.push(chunk));
            req.on('end', () => {
                uploadedBytes = Buffer.concat(chunks).length;
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(`<!doctype html><html><body><p id="upload-ok">UPLOADED:${uploadedBytes}</p></body></html>`);
            });
            return;
        }

        res.writeHead(404);
        res.end('Not Found');
    });

    return {
        start: (port = 0) =>
            new Promise((resolve) => {
                server.listen(port, '127.0.0.1', () => {
                    const address = server.address();
                    resolve(address.port);
                });
            }),
        stop: () =>
            new Promise((resolve) => {
                server.closeAllConnections?.();
                server.close(() => resolve());
            }),
    };
}

async function launchDesktop(userDataDir, downloadDir, serverUrl) {
    const env = { ...process.env };
    delete env.ELECTRON_RUN_AS_NODE;
    env.TRACE_SERVER_URL = serverUrl;
    env.TRACE_TEST_DOWNLOAD_DIR = downloadDir;

    return electron.launch({
        args: [DESKTOP_ROOT, `--user-data-dir=${userDataDir}`],
        env,
    });
}

async function waitForFile(filePath, timeoutMs = 6000) {
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
        if (fs.existsSync(filePath) && fs.statSync(filePath).size > 0) {
            return;
        }
        await new Promise((r) => setTimeout(r, 100));
    }
    throw new Error(`Timed out waiting for downloaded file: ${filePath}`);
}

async function run() {
    const tempRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'trace-desktop-e2e-'));
    const userDataDir = path.join(tempRoot, 'user-data');
    const downloadDir = path.join(tempRoot, 'downloads');
    const fixturePngPath = path.join(tempRoot, 'avatar.png');
    fs.mkdirSync(userDataDir, { recursive: true });
    fs.mkdirSync(downloadDir, { recursive: true });
    fs.writeFileSync(fixturePngPath, TINY_PNG);

    // Plant a legacy trace-desktop-config.json pointing to an unreachable port to verify
    // the app ignores legacy config files completely.
    fs.writeFileSync(
        path.join(userDataDir, 'trace-desktop-config.json'),
        JSON.stringify({ serverUrl: 'http://127.0.0.1:19999' }),
        'utf8'
    );

    const mockServer = createMockServer();
    const port = await mockServer.start(0);
    const serverUrl = `http://127.0.0.1:${port}`;

    let app1 = null;
    let app2 = null;

    try {
        // 1. Launch via TRACE_SERVER_URL in unpackaged mode, verify security isolation, login
        app1 = await launchDesktop(userDataDir, downloadDir, serverUrl);
        const page1 = await app1.firstWindow();
        await page1.waitForSelector('#btn-login', { timeout: 10000 });

        const securityCheck = await page1.evaluate(() => ({
            hasTraceDesktop: typeof window.traceDesktop !== 'undefined',
            hasRequire: typeof window.require !== 'undefined',
            hasProcess: typeof window.process !== 'undefined',
        }));
        assert.deepEqual(securityCheck, {
            hasTraceDesktop: false,
            hasRequire: false,
            hasProcess: false,
        });
        console.log('[PASS] Legacy config ignored; unpackaged TRACE_SERVER_URL loaded with full remote isolation');

        // Verify Aplikasi menu does NOT contain Pengaturan server
        const hasSettingsMenu = await app1.evaluate(({ Menu }) => {
            const menu = Menu.getApplicationMenu();
            const appMenu = menu.items.find((i) => i.label === 'Aplikasi');
            return appMenu.submenu.items.some((i) => /Pengaturan server/i.test(i.label || ''));
        });
        assert.equal(hasSettingsMenu, false);
        console.log('[PASS] Application menu has no server settings entry');

        await Promise.all([
            page1.waitForURL('**/dashboard'),
            page1.click('#btn-login'),
        ]);
        assert.equal(await page1.textContent('#page-title'), 'Dashboard Terautentikasi');
        await app1.close();
        app1 = null;

        // 2. Reopen and verify persistent login session
        app2 = await launchDesktop(userDataDir, downloadDir, serverUrl);
        const page2 = await app2.firstWindow();
        await page2.waitForSelector('#link-evidence', { timeout: 10000 });
        assert.equal(await page2.textContent('#page-title'), 'Dashboard Terautentikasi');
        console.log('[PASS] Session persists across app restart');

        // 3. Same-origin target="_blank" opens in-app child window with shared session
        const [childPage] = await Promise.all([
            app2.waitForEvent('window'),
            page2.click('#link-evidence'),
        ]);
        await childPage.waitForLoadState('domcontentloaded');
        assert.ok(childPage.url().includes('/runs/1/evidence/browser-shot.png'));
        const childHasPreload = await childPage.evaluate(() => typeof window.traceDesktop !== 'undefined');
        assert.equal(childHasPreload, false);
        await childPage.close();
        console.log('[PASS] Evidence screenshot opens in in-app child window with shared session');

        // 4. Downloads: .md, guided-trace JSON, .zip
        await page2.click('#link-report');
        await waitForFile(path.join(downloadDir, 'qa-run-1.md'));
        assert.match(fs.readFileSync(path.join(downloadDir, 'qa-run-1.md'), 'utf8'), /Laporan QA Run #1/);

        await page2.click('#link-guided');
        await waitForFile(path.join(downloadDir, 'guided-run-1-trace.json'));
        assert.equal(JSON.parse(fs.readFileSync(path.join(downloadDir, 'guided-run-1-trace.json'), 'utf8')).run, 1);

        await page2.click('#link-zip');
        await waitForFile(path.join(downloadDir, 'browser-trace-1.zip'));
        console.log('[PASS] All 3 download types (.md, guided-trace JSON, .zip) saved with server filenames');

        // 5. Clipboard write allowed, geolocation denied
        await page2.click('#btn-copy');
        await page2.waitForFunction(() => document.getElementById('copy-status').textContent !== '');
        assert.equal(await page2.textContent('#copy-status'), 'COPIED');

        const clipboardText = await app2.evaluate(({ clipboard }) => clipboard.readText());
        assert.equal(clipboardText, 'https://github.com/irfansandyy/auto-qa-app/pull/1');

        await page2.click('#btn-geo');
        await page2.waitForFunction(() => document.getElementById('geo-status').textContent !== '');
        assert.equal(await page2.textContent('#geo-status'), 'DENIED');
        console.log('[PASS] Clipboard write allowed and non-clipboard permissions denied');

        // 6. window.confirm + keyboard focus
        page2.once('dialog', (d) => d.accept());
        await page2.click('#btn-confirm');
        assert.equal(await page2.textContent('#confirm-status'), 'CONFIRMED');
        await page2.click('#after-confirm-input');
        await page2.keyboard.type('tetap bisa diketik');
        assert.equal(await page2.inputValue('#after-confirm-input'), 'tetap bisa diketik');
        console.log('[PASS] Confirm dialog closes cleanly and keyboard input remains editable');

        // 7. Profile photo upload
        await page2.setInputFiles('#profile-photo', fixturePngPath);
        await Promise.all([
            page2.waitForSelector('#upload-ok'),
            page2.click('#btn-upload'),
        ]);
        const uploadText = await page2.textContent('#upload-ok');
        assert.match(uploadText, /^UPLOADED:\d+$/);
        console.log('[PASS] Profile photo file upload succeeded');

        // Return to dashboard and test logout
        await page2.goto(`${serverUrl}/dashboard`);
        await Promise.all([
            page2.waitForURL('**/login'),
            page2.click('#btn-logout'),
        ]);
        assert.equal(await page2.textContent('#page-title'), 'Masuk TRACE');
        console.log('[PASS] Logout cleared session');

        // 8. Server offline error overlay (only "Coba lagi", no settings button) + recovery
        await mockServer.stop();
        await page2.reload().catch(() => {});

        const errorState = await new Promise((resolve, reject) => {
            const deadline = Date.now() + 8000;
            const poll = async () => {
                const state = await app2.evaluate(async ({ BrowserWindow }) => {
                    const win = BrowserWindow.getAllWindows()[0];
                    const views = win.contentView.children;
                    if (views.length === 0) return null;
                    const last = views[views.length - 1];
                    const url = last.webContents.getURL();
                    if (!url.endsWith('error.html')) return null;
                    return last.webContents.executeJavaScript(`({
                        title: document.getElementById("error-title")?.textContent,
                        hasRetry: Boolean(document.getElementById("btn-retry")),
                        hasSettings: Boolean(document.getElementById("btn-settings"))
                    })`);
                });
                if (state) return resolve(state);
                if (Date.now() > deadline) return reject(new Error('Error overlay did not appear'));
                setTimeout(poll, 150);
            };
            poll();
        });

        assert.equal(errorState.hasRetry, true);
        assert.equal(errorState.hasSettings, false);

        await mockServer.start(port);
        await app2.evaluate(async ({ BrowserWindow }) => {
            const win = BrowserWindow.getAllWindows()[0];
            const views = win.contentView.children;
            const errorView = views[views.length - 1];
            await errorView.webContents.executeJavaScript('document.getElementById("btn-retry").click()');
        });

        await page2.waitForSelector('#btn-login', { timeout: 10000 });
        console.log('[PASS] Offline error screen shows only Coba lagi and recovers on retry');

        await app2.close();
        app2 = null;
        console.log('ALL E2E CHECKS PASSED');
    } finally {
        if (app1) await app1.close().catch(() => {});
        if (app2) await app2.close().catch(() => {});
        await mockServer.stop().catch(() => {});
        fs.rmSync(tempRoot, { recursive: true, force: true });
    }
}

run().catch((err) => {
    console.error('E2E FAILED:', err);
    process.exit(1);
});
