import { randomUUID } from 'node:crypto';
import { access, mkdir, writeFile } from 'node:fs/promises';
import { resolve as resolvePath, join } from 'node:path';
import { inspectHardening, measurePerformance, measureViewport, narrowViewport, summarizeFrontEnd } from './frontend.mjs';
import { PolicyError, assertSameOrigin, validateAction, redactUrl, readOnlyLink } from './policy.mjs';

const actionTimeout = 12000;
const maxLogs = 120;
const maxPreviews = 120;
const countedResources = new Set(['stylesheet', 'image', 'media', 'font', 'script', 'xhr', 'fetch', 'manifest']);
const passiveActions = new Set(['navigate', 'follow_link', 'assert_page', 'assert_text', 'assert_url', 'inspect_frontend', 'inspect_qa', 'screenshot', 'finish']);
const passiveMethods = new Set(['GET', 'HEAD', 'OPTIONS']);
const testWriteMethods = new Set(['POST', 'PUT', 'PATCH']);
const guidedViewport = { width: 375, height: 812 };
const sensitiveActions = /\b(?:delete|destroy|remove|checkout|purchase|buy|pay|transfer|send|publish|invite|grant|revoke|register|create account|reset|change password|admin|hapus|bayar|beli|kirim|daftar)\b/iu;
const privateScreenshotStyle = [
  'input:not([type="submit"]):not([type="button"]):not([type="reset"]), select, textarea, [contenteditable] { color: transparent !important; -webkit-text-fill-color: transparent !important; text-shadow: none !important; caret-color: transparent !important; }',
  '[data-autoqa-private], [data-private] { visibility: hidden !important; }',
].join('\n');

function shortSecretPattern(secret, flags) {
  return new RegExp(String.raw`(?<![\p{L}\p{N}])${secret.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\p{L}\p{N}])`, flags);
}

export class BrowserManager {
  constructor({ chromium, policy, evidenceDir, idleTimeout = 45 * 60 * 1000, maxSessions = 1 }) {
    this.chromium = chromium;
    this.policy = policy;
    this.evidenceDir = resolvePath(evidenceDir);
    this.sessions = new Map();
    this.browser = null;
    this.browserLaunchPromise = null;
    this.pendingCreations = 0;
    this.maxSessions = Math.max(1, Math.min(8, Number.isInteger(maxSessions) ? maxSessions : 1));
    this.idleTimeout = idleTimeout;
    this.cleanupTimer = setInterval(() => this.expire().catch(() => {}), 30000);
    this.cleanupTimer.unref();
  }

  async health() {
    let installed = true;
    try { await access(process.env.PLAYWRIGHT_EXECUTABLE_PATH ?? this.chromium.executablePath()); } catch { installed = false; }
    return { status: 'ok', ready: installed, browser_installed: installed, active_sessions: this.sessions.size, max_sessions: this.maxSessions, local_targets: [...this.policy.localTargets], allow_loopback_localhost: Boolean(this.policy.allowLoopback) };
  }

  async ensureBrowser() {
    if (this.browser) return this.browser;
    if (!this.browserLaunchPromise) {
      this.browserLaunchPromise = this.chromium.launch({
        headless: true,
        chromiumSandbox: process.env.BROWSER_CHROMIUM_SANDBOX === 'true',
        args: ['--disable-dev-shm-usage', '--force-webrtc-ip-handling-policy=disable_non_proxied_udp'],
        ...(process.env.PLAYWRIGHT_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH } : {}),
      }).then((browser) => {
        this.browser = browser;
        return browser;
      }).finally(() => {
        this.browserLaunchPromise = null;
      });
    }
    return this.browserLaunchPromise;
  }

  session(id) {
    const session = this.sessions.get(id);
    if (!session) throw new PolicyError('The browser session was not found or has expired.', 404);
    return session;
  }

  redact(session, value) {
    let result = String(value);
    for (const secret of session.secrets) {
      if (!secret) continue;
      const variants = session.guided ? new Set([secret, new URLSearchParams({ value: secret }).toString().slice(6)]) : [secret];
      for (const variant of variants) {
        const search = session.guided && variant.length < 4
          ? shortSecretPattern(variant, 'gu')
          : variant;
        result = result.replaceAll(search, '[redacted]');
      }
    }
    return result;
  }

  log(session, kind, value) {
    if (session.guided) return;
    session[kind].push({ sequence: ++session.logSequences[kind], value });
    if (session[kind].length > maxLogs) session[kind].shift();
  }

  touchActiveSessions() {
    const now = Date.now();
    for (const session of this.sessions.values()) {
      session.lastUsed = now;
    }
  }

  async withSession(id, callback) {
    const session = this.session(id);
    if (session.busy) throw new PolicyError('The browser session is already processing an operation.', 409);
    session.busy = true;
    session.lastUsed = Date.now();
    try { return await callback(session); } finally { session.busy = false; session.lastUsed = Date.now(); }
  }

  async start({ url, mode = 'public', read_only: readOnly = false, profile, allow_test_writes: allowTestWrites = false }) {
    if (this.sessions.size + this.pendingCreations >= this.maxSessions) {
      const message = this.maxSessions === 1
        ? 'The browser worker supports one session at a time. Close the current session first.'
        : `The browser worker supports up to ${this.maxSessions} concurrent sessions. Wait for an active session to close.`;
      throw new PolicyError(message, 409);
    }
    this.pendingCreations += 1;
    let countedAsSession = false;
    let context;
    let session;
    try {
      const target = await this.policy.check(url, mode);
      const guided = profile === 'guided';
      await mkdir(this.evidenceDir, { recursive: true, mode: 0o700 });
      const browser = await this.ensureBrowser();
      const viewport = readOnly ? { width: 1152, height: 768 } : { width: 1440, height: 960 };
      context = await browser.newContext({ viewport, acceptDownloads: false, serviceWorkers: 'block' });
      context.setDefaultTimeout(actionTimeout);
      context.setDefaultNavigationTimeout(30000);
      const page = await context.newPage();
      session = {
        id: randomUUID(), page, context, origin: target.origin, mode, readOnly, guided, allowTestWrites,
        guidedWrite: null,
        refs: new Set(), links: new Set(), visited: new Set(), epoch: 0, screenshots: 0, previews: 0, findingCaptures: 0, artifacts: [], secrets: new Set(),
        network_errors: [], console_errors: [], logSequences: { network_errors: 0, console_errors: 0 }, lastUsed: Date.now(), busy: false,
        finished: false, tracing: !guided, sourceSha: null, documentStatus: null, documentUrl: null, documentResponse: null,
        javascriptErrors: 0, failedResources: 0,
        guidedEvents: [], pendingEvents: [], loginSubmitted: false,
      };
      if (session.tracing) await context.tracing.start({ screenshots: !readOnly, snapshots: !readOnly });
      await context.route('**/*', async (route) => {
        const request = route.request();
        try {
          if (session.readOnly && !passiveMethods.has(request.method())) throw new PolicyError('This request was skipped during a read-only check.');
          await this.policy.check(request.url(), mode);
          if (session.guided || request.isNavigationRequest()) assertSameOrigin(request.url(), session.origin);
          if (session.guided && !passiveMethods.has(request.method())) await this.guidedRequest(session, route, request);
          else await route.continue();
        } catch (error) {
          if (session.guided) this.guidedEvent(session, { event: 'request_blocked', method: request.method() });
          this.log(session, 'network_errors', { url: redactUrl(request.url()), error: error instanceof PolicyError ? error.message : 'Network policy rejected the request.', blocked: true });
          await route.abort('blockedbyclient').catch(() => {});
        }
      });
      // WebSockets are a separate Playwright interception path. They are disabled
      // for the initial QA scope rather than bypassing HTTP destination checks.
      await context.routeWebSocket('**/*', (socket) => socket.close());
      context.on('page', (popup) => { if (popup !== page) popup.close().catch(() => {}); });
      page.on('download', (download) => download.cancel().catch(() => {}));
      page.on('console', (message) => {
        if (!session.guided && message.type() === 'error') this.log(session, 'console_errors', this.redact(session, message.text()).slice(0, 1000));
        if (message.type() === 'error') this.guidedEvent(session, { event: 'console_error', message: this.redact(session, message.text()).slice(0, 240) });
      });
      page.on('pageerror', (error) => {
        if (session.readOnly || session.guided) session.javascriptErrors = Math.min(maxLogs, session.javascriptErrors + 1);
        this.guidedEvent(session, { event: 'script_error', message: this.redact(session, error.message).slice(0, 240) });
        if (!session.guided) this.log(session, 'console_errors', this.redact(session, error.message).slice(0, 1000));
      });
      page.on('response', async (response) => {
        let mainDocument = false;
        try {
          const request = response.request();
          const responseUrl = new URL(response.url());
          if (request.isNavigationRequest() && request.frame() === page.mainFrame() && responseUrl.origin === session.origin) {
            mainDocument = true;
            session.documentStatus = response.status();
            session.documentUrl = response.url();
            if (session.guided || session.readOnly) session.documentResponse = response;
          } else if ((session.readOnly || session.guided) && response.status() >= 400 && response.status() < 600
            && !request.isNavigationRequest() && request.frame() === page.mainFrame() && !request.redirectedFrom()
            && responseUrl.origin === session.origin && responseUrl.pathname !== '/favicon.ico'
            && countedResources.has(request.resourceType())) {
            session.failedResources = Math.min(maxLogs, session.failedResources + 1);
          }
        } catch { /* A detached frame has no useful source identity. */ }
        if (!session.guided && response.status() >= 400) this.log(session, 'network_errors', {
          url: redactUrl(response.url()),
          status: response.status(),
          ...(session.readOnly ? { main_document: mainDocument } : {}),
        });
        if (session.guided && response.status() >= 400) {
          const url = new URL(response.url());
          this.guidedEvent(session, { event: 'http_error', status: response.status(), method: response.request().method(),
            path: this.redact(session, url.pathname).slice(0, 160) });
        }
        if (mainDocument) {
          try {
            const sha = await response.headerValue('x-autoqa-commit');
            if (sha && /^[a-f0-9]{40,64}$/i.test(sha)) session.sourceSha = sha.toLowerCase();
          } catch { /* A detached frame has no useful source identity. */ }
        }
      });
      if (!guided) page.on('requestfailed', (request) => this.log(session, 'network_errors', { url: redactUrl(request.url()), error: request.failure()?.errorText ?? 'Request failed.' }));
      this.sessions.set(session.id, session);
      this.pendingCreations = Math.max(0, this.pendingCreations - 1);
      countedAsSession = true;
      await this.navigate(session, target.href);
      const snapshot = await this.observe(session);
      const preview = await this.preview(session);
      return {
        ...(guided ? { accessibility: await this.accessibility(session), passive_errors: session.pendingEvents.splice(0) } : {}),
        session_id: session.id,
        snapshot,
        ...(preview ? { preview_artifact: preview } : {}),
        network_errors: session.network_errors.map(({ value }) => value),
        console_errors: session.console_errors.map(({ value }) => value),
      };
    } catch (error) {
      if (session) this.sessions.delete(session.id);
      if (context) await context.close().catch(() => {});
      if (!countedAsSession) {
        this.pendingCreations = Math.max(0, this.pendingCreations - 1);
        countedAsSession = true;
      }
      if (profile === 'guided' && this.sessions.size === 0 && this.pendingCreations === 0) await this.closeBrowser();
      throw error;
    } finally {
      if (!countedAsSession) {
        this.pendingCreations = Math.max(0, this.pendingCreations - 1);
      }
    }
  }

  async guidedRequest(session, route, request) {
    const permission = session.guidedWrite;
    if (!permission || !testWriteMethods.has(request.method())
      || sensitiveActions.test(new URL(request.url()).pathname)
      || (permission.loginUrl && (request.method() !== 'POST' || request.url() !== permission.loginUrl))) {
      throw new PolicyError('This request was skipped during guided QA.');
    }
    session.guidedWrite = null;
    if (permission.loginUrl) session.loginSubmitted = true;
    const response = await route.fetch({ maxRedirects: 0 });
    try {
      const location = response.headers().location;
      if (location && response.status() >= 300 && response.status() < 400) {
        assertSameOrigin(new URL(location, request.url()).href, session.origin);
        if (![301, 302, 303].includes(response.status())) throw new PolicyError('Guided QA blocked a redirect that would resend form data.');
      }
      await route.fulfill({ response });
    } finally { await response.dispose(); }
  }

  async guidedControl(session, locator, action) {
    const control = await locator.evaluate((element) => {
      const form = element.form ?? element.closest('form');
      const type = element.type ?? '';
      const formUrl = element.getAttribute('formaction') ? element.formAction : form?.action;
      const labels = [...(element.labels ?? [])].map((label) => label.innerText).join(' ');
      const text = [element.getAttribute('aria-label'), element.innerText, labels, element.name, element.id].filter(Boolean).join(' ').slice(0, 500);
      const password = form?.querySelectorAll('input[type="password"]');
      const submitLabels = [...(form?.elements ?? [])].filter((field) => field.type === 'submit').map((field) => field.innerText || field.value || field.getAttribute('aria-label') || field.getAttribute('title')).join(' ');
      const login = form && password?.length === 1
        && (element.formMethod || form.method).toLowerCase() === 'post'
        && /(?:login|log[-_ ]?in|sign[-_ ]?in|masuk|session)/i.test(`${formUrl ?? ''} ${submitLabels}`);
      return {
        type, text, loginUrl: login && password[0].value.length > 0 ? formUrl : null,
        linkUrl: element instanceof HTMLAnchorElement ? element.href : null,
        credentialField: login && (element.tagName === 'SELECT' || (element.tagName === 'INPUT' && ['password', 'email', 'text', 'number', 'tel', 'search'].includes(type))),
      };
    });
    if (sensitiveActions.test(control.text)) throw new PolicyError('This control is outside normal guided QA.');
    if (action.tool === 'click' && control.linkUrl) {
      const link = assertSameOrigin(control.linkUrl, session.origin);
      if (sensitiveActions.test(decodeURIComponent(link.pathname))) throw new PolicyError('This link is outside normal guided QA.');
    }
    if (['fill', 'select'].includes(action.tool)) {
      if (action.sensitive === true && !control.credentialField) throw new PolicyError('Test credentials can only be entered in a sign-in field.');
      if (control.type === 'password' && action.sensitive !== true) throw new PolicyError('Use the configured test credential for password fields.');
      if (action.sensitive === true) session.secrets.add(action.value);
    }
    const submit = (action.tool === 'click' && control.type === 'submit') || (action.tool === 'press' && action.key === 'Enter');
    if (submit && control.loginUrl && session.secrets.size > 0) {
      session.guidedWrite = { loginUrl: assertSameOrigin(control.loginUrl, session.origin).href };
    } else if (session.allowTestWrites && action.sensitive !== true && ['click', 'press', 'fill', 'select'].includes(action.tool)) {
      session.guidedWrite = {};
    }
  }

  async navigate(session, url) {
    session.javascriptErrors = 0;
    session.failedResources = 0;
    const response = await session.page.goto(url, { waitUntil: 'domcontentloaded' });
    if (session.guided) await session.page.waitForLoadState('networkidle', { timeout: 2000 }).catch(() => {});
    if (response) {
      session.documentStatus = response.status();
      session.documentUrl = response.url();
      if (session.readOnly || session.guided) session.documentResponse = response;
    }
  }

  async inspectFrontend(session, sectors = null) {
    const { page } = session;
    const pageUrl = page.url();
    const ui = sectors === null || sectors.includes('ui');
    const ux = sectors === null || sectors.includes('ux');
    const security = sectors === null || sectors.includes('security');
    await page.waitForLoadState('load', { timeout: 2000 }).catch(() => {});
    const hardening = security ? await inspectHardening(session.documentResponse, pageUrl).catch(() => null) : null;
    const performance = sectors?.includes('performance') ? await measurePerformance(page).catch(() => null) : null;

    let frontend;
    let preview;
    if (ui || ux) {
      const desktopViewport = page.viewportSize();
      const options = { ui, ux, extended: sectors !== null };
      const desktop = await measureViewport(page, options);
      let mobile;
      try {
        await page.setViewportSize(session.guided ? guidedViewport : narrowViewport);
        mobile = await measureViewport(page, options);
        if (page.url() !== pageUrl) throw new PolicyError('The page navigated during the responsive check.', 409);
        preview = await this.preview(session);
      } finally {
        await page.setViewportSize(desktopViewport);
      }
      frontend = summarizeFrontEnd(desktop, mobile);
      if (ux && options.extended) {
        frontend.controls_without_labels = Math.max(...[desktop, mobile].map((measurement) =>
          measurement.unlabeled_controls + measurement.unnamed_buttons + measurement.placeholder_only_controls));
      }
      if (ui && session.javascriptErrors > 0) frontend.findings.push({ code: 'javascript_error', count: session.javascriptErrors });
      if (ui && session.failedResources > 0) frontend.findings.push({ code: 'failed_resource', count: session.failedResources });
    }
    if (page.url() !== pageUrl) throw new PolicyError('The page navigated during the browser review.', 409);

    let hardeningHeaders = null;
    if (security && session.documentResponse) {
      const expected = new URL(pageUrl);
      expected.hash = '';
      if (session.documentResponse.url() === expected.href) {
        const headerNames = ['strict-transport-security', 'x-content-type-options', 'content-security-policy', 'x-frame-options', 'referrer-policy', 'permissions-policy'];
        const values = await Promise.all(headerNames.map((name) => session.documentResponse.headerValue(name).catch(() => null)));
        hardeningHeaders = Object.fromEntries(headerNames.map((name, idx) => [name, values[idx] ? String(values[idx]).slice(0, 300) : null]));
      }
    }

    return {
      ...(frontend ? { frontend } : {}),
      ...(hardening ? { hardening } : {}),
      ...(hardeningHeaders ? { hardening_headers: hardeningHeaders } : {}),
      ...(performance ? { performance } : {}),
      ...(preview ? { preview_artifact: preview } : {}),
    };
  }

  async observe(session) {
    assertSameOrigin(session.page.url(), session.origin);
    await this.policy.check(session.page.url(), session.mode);
    const epoch = ++session.epoch;
    const snapshot = await session.page.evaluate(({ epoch, readOnly, guided }) => {
      const short = (value, limit) => String(value ?? '').replace(/\s+/g, ' ').trim().slice(0, limit);
      const hasValue = (element) => {
        if (['checkbox', 'radio'].includes(element.type)) return Boolean(element.checked);
        if (element.type === 'file') return Boolean(element.files?.length);
        if (element.tagName === 'SELECT') return [...element.selectedOptions].some((option) => option.value !== '');
        return String(element.value ?? '').length > 0;
      };
      for (const element of document.querySelectorAll('[data-autoqa-ref]')) element.removeAttribute('data-autoqa-ref');
      const elements = [];
      const candidates = document.querySelectorAll('a[href],button,input:not([type="hidden"]),select,textarea,[role="button"],[role="link"],[role="checkbox"],[role="radio"],[role="combobox"],[contenteditable="true"]');
      for (const element of candidates) {
        if (elements.length >= 80) break;
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        if (!rect.width || !rect.height || style.visibility === 'hidden' || style.display === 'none'
          || (guided && element.closest('[hidden], [inert], [aria-hidden="true"], [data-private], [data-autoqa-private]'))) continue;
        const id = `e${epoch}-${elements.length + 1}`;
        element.setAttribute('data-autoqa-ref', id);
        const labels = element.labels ? [...element.labels].map((label) => label.innerText).join(' ') : '';
        const labelledBy = (element.getAttribute('aria-labelledby') ?? '').split(/\s+/).map((id) => document.getElementById(id)?.innerText ?? '').join(' ');
        const submitLabel = element.tagName === 'INPUT' && ['submit', 'button', 'reset'].includes(element.type) ? element.value : '';
        elements.push({
          id, tag: element.tagName.toLowerCase(), role: element.getAttribute('role') ?? '',
          label: short(element.getAttribute('aria-label') || labelledBy || labels || element.getAttribute('placeholder') || element.getAttribute('title') || submitLabel, 160),
          text: short(element.innerText, 200), type: element.getAttribute('type') ?? '',
          disabled: Boolean(element.disabled || element.getAttribute('aria-disabled') === 'true'),
          ...(['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName) ? {
            required: Boolean(element.required || element.getAttribute('aria-required') === 'true'),
            has_value: hasValue(element),
            ...(guided ? { autocomplete: short(element.getAttribute('autocomplete'), 30), placeholder: short(element.getAttribute('placeholder'), 160), name: short(element.getAttribute('name'), 80) } : {}),
          } : {}),
          ...(element.tagName === 'SELECT' ? { options: [...element.options].slice(0, 25).map((option) => ({ value: short(option.value, 160), text: short(option.text, 160) })) } : {}),
          ...((readOnly || guided) && element.tagName === 'A' && !element.hasAttribute('download') && !element.closest('form, [hidden], [inert], [aria-hidden="true"]')
            ? { href_candidate: element.href }
            : {}),
        });
      }
      const body = document.body;
      const text = short(body?.innerText, 4000);
      const hasVisibleContent = () => {
        if (!body?.checkVisibility({ opacityProperty: true, visibilityProperty: true })) return false;
        return Boolean(text) || [...document.images].some((image) => {
          const { width, height } = image.getBoundingClientRect();
          return image.naturalWidth > 0 && width > 0 && height > 0
            && image.checkVisibility({ opacityProperty: true, visibilityProperty: true });
        });
      };
      return {
        url: location.href, title: document.title.slice(0, 200), text, elements,
        ...(guided ? { surface_ready: true } : {}),
        ...((readOnly || guided) ? { has_visible_content: hasVisibleContent() } : {}),
        ...(guided ? { visible_lines: (body?.innerText ?? '').slice(0, 8000).split(/\r?\n/).map((line) => short(line, 180)).filter(Boolean).slice(0, 75) } : {}),
      };
    }, { epoch, readOnly: session.readOnly, guided: session.guided });
    session.refs = new Set(snapshot.elements.map((element) => element.id));
    session.links = new Set();
    if (session.readOnly || session.guided) {
      const documentUrl = new URL(snapshot.url);
      documentUrl.hash = '';
      snapshot.document_status = documentUrl.href === session.documentUrl ? session.documentStatus : null;
    }
    if (session.guided) {
      const url = new URL(snapshot.url);
      const visited = readOnlyLink(url.href, '', session.origin);
      if (visited && snapshot.document_status >= 200 && snapshot.document_status < 300 && this.redact(session, visited) === visited) {
        session.visited.add(visited);
        if (session.visited.size > 30) session.visited.delete(session.visited.values().next().value);
      }
      url.search = '';
      url.hash = '';
      snapshot.url = this.redact(session, url.href);
      snapshot.visible_lines = (snapshot.visible_lines ?? []).map((line) => this.redact(session, line));
    } else snapshot.url = redactUrl(snapshot.url);
    snapshot.title = this.redact(session, snapshot.title);
    snapshot.text = this.redact(session, snapshot.text);
    for (const element of snapshot.elements) {
      element.label = this.redact(session, element.label);
      element.text = this.redact(session, element.text);
      if (session.guided) {
        if (element.placeholder) element.placeholder = this.redact(session, element.placeholder);
        if (element.autocomplete) element.autocomplete = this.redact(session, element.autocomplete);
        if (element.name) element.name = this.redact(session, element.name);
        for (const option of element.options ?? []) {
          option.value = this.redact(session, option.value);
          option.text = this.redact(session, option.text);
        }
      }
      if ((session.readOnly || session.guided) && element.href_candidate) {
        const url = readOnlyLink(element.href_candidate, element.label + ' ' + element.text, session.origin);
        if (url && !element.disabled && (!session.guided || this.redact(session, url) === url)) {
          element.read_only_url = url;
          session.links.add(url);
        }
      }
      delete element.href_candidate;
    }
    if (session.sourceSha) snapshot.source_sha = session.sourceSha;
    return snapshot;
  }

  async snapshot(id) {
    return this.withSession(id, (session) => this.observe(session));
  }

  async screenshot(session) {
    if (session.guided) throw new PolicyError('Screenshots are unavailable during guided QA.');
    assertSameOrigin(session.page.url(), session.origin);
    await this.policy.check(session.page.url(), session.mode);
    if (session.screenshots >= 80) throw new PolicyError('This session has reached the 80-screenshot limit.');
    const filename = `browser-${session.id}-${++session.screenshots}.png`;
    await this.capture(session, filename);
    session.artifacts.push({ type: 'screenshot', filename });
    return filename;
  }

  async preview(session) {
    if ((!session.readOnly && !session.guided) || session.previews >= maxPreviews) return null;
    if (session.guided && !await this.mayCapture(session)) return null;
    const filename = `browser-${session.id}-preview-${++session.previews}.png`;
    try {
      assertSameOrigin(session.page.url(), session.origin);
      await this.policy.check(session.page.url(), session.mode);
      await this.capture(session, filename);
      session.artifacts.push({ type: 'preview', filename });
      return filename;
    } catch {
      return null;
    }
  }

  async capture(session, filename) {
    const path = join(this.evidenceDir, filename);
    if (!session.readOnly && !session.guided) {
      await session.page.screenshot({ path, fullPage: false, animations: 'disabled' });
      return;
    }
    await writeFile(path, await this.capturePrivate(session), { flag: 'wx', mode: 0o600 });
  }

  async mayCapture(session) {
    return !session.secrets.size || session.loginSubmitted;
  }

  async capturePrivate(session, options = {}) {
    const url = session.page.url();
    const mask = [];
    if (typeof session.page.locator === 'function') {
      mask.push(session.page.locator('input[type="password"]'));
    }
    if (session.guided) {
      for (const secret of session.secrets) {
        if (!secret) continue;
        for (const text of [secret, encodeURIComponent(secret), new URLSearchParams({ value: secret }).toString().slice(6)]) {
          if (typeof session.page.getByText === 'function') {
            mask.push(session.page.getByText(text.length < 4 ? shortSecretPattern(text, 'u') : text));
          }
        }
      }
    }
    const bytes = await session.page.screenshot({ fullPage: false, timeout: 12000, style: privateScreenshotStyle, mask, ...options });
    try {
      if (new URL(session.page.url()).origin !== new URL(url).origin) {
        throw new PolicyError('The page moved to a different origin before the screenshot was ready.');
      }
    } catch (error) {
      if (error instanceof PolicyError) throw error;
    }
    return bytes;
  }

  async stopTrace(session) {
    if (!session.tracing) return;
    const filename = `browser-${session.id}-trace.zip`;
    await session.context.tracing.stop({ path: join(this.evidenceDir, filename) });
    session.tracing = false;
    session.artifacts.push({ type: 'trace', filename });
  }

  async accessibility(session) {
    const raw = await session.page.locator('body').ariaSnapshot({ timeout: 3500 }).catch(() => '');
    return this.redact(session, raw.split('\n')
      .filter((line) => !/^(?:\s*-\s*)(?:generic|paragraph|img|separator|presentation|none)(?=[:\s]|$)/.test(line))
      .slice(0, 100).map((line) => line.slice(0, 200)).join('\n')).slice(0, 6000);
  }

  async inspectionImages(session) {
    if (!await this.mayCapture(session)) return [];
    const { page } = session;
    const original = page.viewportSize();
    const images = [];
    try {
      for (const viewport of [{ width: 1024, height: 768 }, guidedViewport]) {
        await page.setViewportSize(viewport);
        const image = await this.capturePrivate(session, { type: 'jpeg', quality: 35 }).catch(() => null);
        if (image && image.length <= 160_000) {
          images.push({ label: `${viewport.width} × ${viewport.height}`, data: image.toString('base64') });
        }
      }
    } catch {
      // The accessibility snapshot remains usable if a screenshot times out.
    } finally {
      if (original) await page.setViewportSize(original).catch(() => {});
    }
    return images;
  }

  async findingEvidence(session) {
    if (session.findingCaptures >= 60 || !await this.mayCapture(session)) return null;
    const filename = `browser-${session.id}-finding-${++session.findingCaptures}.png`;
    try {
      await this.capture(session, filename);
      session.artifacts.push({ type: 'preview', filename });
      return filename;
    } catch {
      return null;
    }
  }

  guidedEvent(session, event) {
    if (!session.guided) return;
    session.guidedEvents.push(event);
    if (session.guidedEvents.length > maxLogs) session.guidedEvents.shift();
    session.pendingEvents.push(event);
    if (session.pendingEvents.length > maxLogs) session.pendingEvents.shift();
  }

  async act(id, input) {
    return this.withSession(id, async (session) => {
      if (session.finished) throw new PolicyError('This browser session has finished. Start a new session for more actions.', 409);
      assertSameOrigin(session.page.url(), session.origin);
      await this.policy.check(session.page.url(), session.mode);
      const action = validateAction(input, session.refs);
      if (session.readOnly && !passiveActions.has(action.tool)) throw new PolicyError('This action is unavailable during a read-only check.');
      if (!session.readOnly && !session.guided && ['assert_page', 'inspect_frontend', 'inspect_qa'].includes(action.tool)) throw new PolicyError('Page checks require a read-only session.');
      if (!session.guided && ['inspect_page', 'hover', 'scroll', 'collect_events', 'report_evidence'].includes(action.tool)) throw new PolicyError('This tool requires a guided session.');
      if (action.tool === 'collect_events' || action.tool === 'report_evidence') {
        const evidence = action.tool === 'report_evidence' ? await this.findingEvidence(session) : null;
        return { ...(evidence ? { preview_artifact: evidence } : {}), passive_errors: session.pendingEvents.splice(0).slice(-15) };
      }
      const expectedPageUrl = action.tool === 'assert_page' && action.url !== undefined
        ? assertSameOrigin(action.url, session.origin).href
        : null;
      const locator = action.id ? session.page.locator(`[data-autoqa-ref="${action.id}"]`) : null;
      const logStart = { network: session.logSequences.network_errors, console: session.logSequences.console_errors };
      let assertion;
      let artifact;
      let frontendInspection;
      let images;
      let linkDestination;
      if (action.tool === 'follow_link') {
        if (!session.readOnly || !session.links.has(action.url)) throw new PolicyError('Link checks require an approved read-only destination.');
        const link = await locator.evaluate((element) => ({
          href: element instanceof HTMLAnchorElement ? element.href : null,
          label: element.getAttribute('aria-label') || element.innerText,
          target: element.getAttribute('target'),
          blocked: element.hasAttribute('download') || !!element.closest('form, [inert], [hidden], [aria-hidden="true"]'),
        }));
        if (link.blocked || (link.target && link.target !== '_self') || readOnlyLink(link.href, link.label, session.origin) !== action.url) {
          throw new PolicyError('The visible link changed or cannot be checked safely.');
        }
        const originalUrl = session.page.url();
        await this.policy.check(action.url, session.mode);
        session.javascriptErrors = 0;
        session.failedResources = 0;
        try {
          await locator.click({ timeout: 2500 });
          await session.page.waitForURL((url) => url.href !== originalUrl, { timeout: 2500, waitUntil: 'domcontentloaded' });
        } catch (error) {
          if (error.name !== 'TimeoutError') throw error;
        }
        linkDestination = { expected: action.url, navigated: session.page.url() !== originalUrl };
      } else if (action.tool === 'navigate') {
        const url = assertSameOrigin(action.url, session.origin);
        if ((session.readOnly || session.guided) && !session.links.has(url.href) && !(session.guided && session.visited.has(url.href))) {
          throw new PolicyError(session.guided
            ? 'Guided QA can only follow a visible link or revisit a page it opened earlier.'
            : 'Read-only checks can only follow a visible page link from the latest snapshot.');
        }
        await this.policy.check(url.href, session.mode);
        await this.navigate(session, url.href);
      } else if (['click', 'fill', 'select', 'press', 'hover', 'scroll'].includes(action.tool)) {
        await this.interact(session, locator, action);
      } else if (action.tool === 'assert_text') {
        await session.page.waitForFunction((text) => document.body?.innerText.includes(text), action.text, { timeout: 3000 }).catch(() => {});
        const text = await session.page.locator('body').innerText();
        assertion = { type: 'text', expected: this.redact(session, action.text), passed: text.includes(action.text) };
      } else if (action.tool === 'assert_url') {
        const expected = assertSameOrigin(action.url, session.origin);
        await session.page.waitForURL(expected.href, { timeout: 3000 }).catch(() => {});
        assertion = { type: 'url', expected: this.redact(session, redactUrl(expected.href)), passed: session.page.url() === expected.href };
      } else if (['inspect_frontend', 'inspect_qa'].includes(action.tool)) {
        frontendInspection = await this.inspectFrontend(session, action.sectors ?? null);
      } else if (action.tool === 'inspect_page') {
        images = await this.inspectionImages(session);
      } else if (action.tool === 'screenshot' || (action.tool === 'finish' && !session.guided)) {
        artifact = session.readOnly ? await this.preview(session) : await this.screenshot(session);
      }
      if (action.tool === 'finish') { await this.stopTrace(session); session.finished = true; }
      const snapshot = await this.observe(session);
      if (linkDestination) {
        assertion = { type: 'link', expected: linkDestination.expected, navigated: linkDestination.navigated,
          passed: linkDestination.navigated && snapshot.has_visible_content && snapshot.document_status >= 200 && snapshot.document_status < 300 };
      } else if (action.tool === 'assert_page') {
        const matchesUrl = expectedPageUrl === null || session.page.url() === expectedPageUrl;
        assertion = {
          type: 'page',
          expected: 'The page responds successfully and renders content.',
          passed: matchesUrl && snapshot.document_status >= 200 && snapshot.document_status < 300 && snapshot.has_visible_content,
        };
      }
      const preview = action.sensitive === true
        ? null
        : (frontendInspection?.preview_artifact
          ? frontendInspection.preview_artifact
          : (action.tool === 'screenshot' || action.tool === 'finish' ? artifact : await this.preview(session)));
      if (assertion && !assertion.passed && !session.guided) artifact = session.readOnly ? preview : await this.screenshot(session);
      return {
        snapshot,
        network_errors: session.network_errors.filter(({ sequence }) => sequence > logStart.network).map(({ value: error }) => ({ ...error, url: this.redact(session, error.url) })),
        console_errors: session.console_errors.filter(({ sequence }) => sequence > logStart.console).map(({ value: error }) => this.redact(session, error)),
        ...(assertion ? { assertion } : {}),
        ...(artifact ? { artifact } : {}),
        ...(preview ? { preview_artifact: preview } : {}),
        ...(session.guided && action.sensitive !== true ? { accessibility: await this.accessibility(session), passive_errors: session.pendingEvents.splice(0) } : {}),
        ...(images ? { images } : {}),
        ...frontendInspection,
        ...(action.tool === 'finish' ? { artifacts: session.artifacts, finished: true } : {}),
      };
    });
  }

  async interact(session, locator, action) {
    const focus = locator ?? (session.guided && action.key === 'Enter' ? session.page.locator(':focus') : null);
    try {
      if (session.guided && focus) await this.guidedControl(session, focus, action);
      if (action.tool === 'click') await locator.click();
      else if (action.tool === 'hover') await locator.hover();
      else if (action.tool === 'scroll') await locator.scrollIntoViewIfNeeded();
      else if (action.tool === 'fill') {
        if (!session.guided && await locator.getAttribute('type') === 'password') session.secrets.add(action.value);
        await locator.fill(action.value);
      } else if (action.tool === 'select') {
        if (session.guided) await locator.selectOption([{ value: action.value }, { label: action.value }]);
        else await locator.selectOption(action.value);
      }
      else if (locator) await locator.press(action.key);
      else await session.page.keyboard.press(action.key);
      if (session.guided) await session.page.waitForLoadState('networkidle', { timeout: 1500 }).catch(() => {});
    } finally {
      if (session.guided) session.guidedWrite = null;
    }
  }

  async close(id) {
    return this.withSession(id, async (session) => {
      try {
        await this.stopTrace(session);
      } finally {
        try { await session.context.close(); }
        finally {
          this.sessions.delete(id);
          if (session.guided && this.sessions.size === 0 && this.pendingCreations === 0) await this.closeBrowser();
        }
      }
      return { closed: true, artifacts: session.artifacts, ...(session.guided ? { diagnostics: session.guidedEvents } : {}) };
    });
  }

  async closeBrowser() {
    const browser = this.browser;
    this.browser = null;
    if (browser) await browser.close().catch(() => {});
  }

  async expire() {
    for (const [id, session] of this.sessions) {
      if (!session.busy && Date.now() - session.lastUsed > this.idleTimeout) await this.close(id).catch(() => {});
    }
  }

  async shutdown() {
    clearInterval(this.cleanupTimer);
    for (const [id, session] of this.sessions) {
      await this.stopTrace(session).catch(() => {});
      await session.context.close().catch(() => {});
      this.sessions.delete(id);
    }
    await this.browser?.close();
  }
}
