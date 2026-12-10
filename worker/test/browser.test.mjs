import test from 'node:test';
import assert from 'node:assert/strict';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { BrowserManager } from '../browser.mjs';
import { inspectHardening } from '../frontend.mjs';
import { createTargetPolicy, parseLocalTargets } from '../policy.mjs';

function browserFixture() {
  const operations = [];
  const events = new Map();
  const page = {
    currentUrl: 'about:blank',
    url() { return this.currentUrl; },
    on(event, callback) { events.set(event, callback); },
    mainFrame() { return this; },
    async goto(url) { this.currentUrl = url; operations.push({ tool: 'navigate', url }); },
    async evaluate(callback, { epoch }) { return { url: this.currentUrl, title: 'Registration', text: 'Welcome', elements: [{ id: `e${epoch}-1`, tag: 'input', role: '', label: 'Password', text: '', type: 'password' }] }; },
    locator(selector) {
      return {
        async click() { operations.push({ tool: 'click', selector }); },
        async fill(value) { operations.push({ tool: 'fill', selector, value }); },
        async selectOption(value) { operations.push({ tool: 'select', selector, value }); },
        async press(key) { operations.push({ tool: 'press', selector, key }); },
        async getAttribute() { return 'password'; },
        async innerText() { return 'Welcome'; },
      };
    },
    async waitForFunction() {},
    async waitForURL() {},
    async screenshot(options) { operations.push({ tool: 'screenshot', ...options }); },
  };
  const context = {
    setDefaultTimeout() {}, setDefaultNavigationTimeout() {},
    async newPage() { return page; },
    async route(pattern, callback) { this.routeHandler = callback; },
    async routeWebSocket(pattern, callback) { this.socketHandler = callback; },
    on() {},
    tracing: { async start() {}, async stop(options) { operations.push({ tool: 'trace', ...options }); } },
    async close() { operations.push({ tool: 'close' }); },
  };
  const chromium = {
    executablePath: () => process.execPath,
    async launch() { return { async newContext() { return context; }, async close() {} }; },
  };
  const manager = new BrowserManager({ chromium, policy: createTargetPolicy({ localTargets: parseLocalTargets('http://localhost:8080') }), evidenceDir: join(tmpdir(), 'autoqa-browser-unit-evidence') });
  return { manager, page, context, operations, events };
}

test('browser limits concurrency and rejects references after reobservation', async () => {
  const { manager, operations } = browserFixture();
  try {
    const first = manager.start({ url: 'http://localhost:8080/', mode: 'local' });
    await assert.rejects(manager.start({ url: 'http://localhost:8080/', mode: 'local' }), /one session/);
    const { session_id, snapshot } = await first;
    const result = await manager.act(session_id, { tool: 'fill', id: snapshot.elements[0].id, value: 'private-password' });
    assert.notEqual(result.snapshot.elements[0].id, snapshot.elements[0].id);
    await assert.rejects(manager.act(session_id, { tool: 'click', id: snapshot.elements[0].id }), /stale/);
    assert.equal(operations.filter((operation) => operation.tool === 'fill').length, 1);
    assert.equal(manager.redact(manager.session(session_id), 'Error private-password'), 'Error [redacted]');
  } finally { await manager.shutdown(); }
});

test('network interception blocks private assets and cross-origin redirects', async () => {
  const { manager, context, page } = browserFixture();
  try {
    await manager.start({ url: 'http://1.1.1.1/', mode: 'public' });
    async function request(url, navigation = false) {
      let outcome;
      const fakeRequest = { url: () => url, isNavigationRequest: () => navigation, frame: () => page };
      await context.routeHandler({ request: () => fakeRequest, async continue() { outcome = 'continue'; }, async abort() { outcome = 'abort'; } });
      return outcome;
    }
    assert.equal(await request('http://169.254.169.254/latest/meta-data/'), 'abort');
    assert.equal(await request('http://127.0.0.1/admin'), 'abort');
    assert.equal(await request('http://8.8.8.8/redirect', true), 'abort');
    assert.equal(await request('http://8.8.8.8/public.css'), 'continue');
    assert.equal(await request('http://1.1.1.1/register', true), 'continue');
  } finally { await manager.shutdown(); }
});

test('screenshots require the target origin and finish stops further actions', async () => {
  const { manager, page, operations } = browserFixture();
  try {
    const { session_id } = await manager.start({ url: 'http://localhost:8080/', mode: 'local' });
    page.currentUrl = 'http://outside.example/';
    await assert.rejects(manager.act(session_id, { tool: 'screenshot' }), /selected target/);
    assert.equal(operations.filter((operation) => operation.tool === 'screenshot').length, 0);
    page.currentUrl = 'http://localhost:8080/';
    const result = await manager.act(session_id, { tool: 'finish' });
    assert.equal(result.finished, true);
    assert.deepEqual(result.artifacts.map((artifact) => artifact.type), ['screenshot', 'trace']);
    for (const { filename } of result.artifacts) assert.match(filename, /^browser-[a-z0-9-]+\.(png|zip)$/);
    await assert.rejects(manager.act(session_id, { tool: 'screenshot' }), /has finished/);
    assert.equal((await manager.close(session_id)).closed, true);
    await assert.rejects(manager.snapshot(session_id), /not found/);
  } finally { await manager.shutdown(); }
});

test('bounded logs still return new errors after the ring fills', async () => {
  const { manager, events } = browserFixture();
  try {
    const { session_id } = await manager.start({ url: 'http://localhost:8080/', mode: 'local' });
    const session = manager.session(session_id);
    for (let index = 0; index < 150; index++) manager.log(session, 'console_errors', `initial-${index}`);
    const originalObserve = manager.observe.bind(manager);
    manager.observe = async (current) => {
      events.get('console')({ type: () => 'error', text: () => 'new-error' });
      return originalObserve(current);
    };
    const result = await manager.act(session_id, { tool: 'assert_text', text: 'Welcome' });
    assert.deepEqual(result.console_errors, ['new-error']);
    assert.equal(session.console_errors.length, 120);
  } finally { await manager.shutdown(); }
});

test('failed automatic previews do not interrupt a browser session', async () => {
  const { manager, page } = browserFixture();
  page.screenshot = async () => { throw new Error('Capture timed out'); };
  try {
    const { session_id, preview_artifact, snapshot } = await manager.start({
      url: 'http://localhost:8080/', mode: 'local', read_only: true,
    });
    assert.equal(preview_artifact, undefined);
    assert.equal(snapshot.title, 'Registration');
    assert.equal((await manager.act(session_id, { tool: 'assert_text', text: 'Welcome' })).assertion.passed, true);
    assert.equal((await manager.close(session_id)).closed, true);
  } finally { await manager.shutdown(); }
});

test('hardening review exposes allowlisted positive signals only for the rendered document response', async () => {
  const headers = {
    'strict-transport-security': 'max-age=3600; includeSubDomains',
    'x-content-type-options': 'nosniff',
    'content-security-policy': 'frame-ancestors *',
    'x-frame-options': 'ALLOW-FROM https://example.test',
  };
  const queried = [];
  const response = {
    url: () => 'https://owned.example/page',
    async headerValue(name) { queried.push(name); return headers[name]; },
  };
  assert.equal(await inspectHardening(response, 'https://owned.example/other'), null);
  assert.deepEqual(queried, []);
  assert.deepEqual(await inspectHardening(response, 'https://owned.example/page#content'), {
    https: true, hsts: true, nosniff: true, csp: true, frame_restriction: false,
  });
  assert.deepEqual(queried, Object.keys(headers));

  headers['strict-transport-security'] = 'max-age=0';
  headers['x-frame-options'] = 'SAMEORIGIN';
  assert.deepEqual(await inspectHardening(response, 'https://owned.example/page'), {
    https: true, hsts: false, nosniff: true, csp: true, frame_restriction: true,
  });
});

test('BrowserManager defaults idleTimeout to 45m and touchActiveSessions refreshes active sessions', async () => {
  const { manager } = browserFixture();
  try {
    assert.equal(manager.idleTimeout, 45 * 60 * 1000);
    const { session_id } = await manager.start({ url: 'http://localhost:8080/', mode: 'local' });
    const session = manager.session(session_id);
    const staleTimestamp = Date.now() - 10 * 60 * 1000;
    session.lastUsed = staleTimestamp;
    manager.idleTimeout = 60 * 1000;

    manager.touchActiveSessions();

    assert.ok(session.lastUsed > staleTimestamp);
    await manager.expire();
    assert.equal(manager.sessions.size, 1);
  } finally { await manager.shutdown(); }
});

test('guided observe includes redacted name attribute on form controls and preserves password protections', async () => {
  const { manager, page } = browserFixture();
  const makeElement = (attrs, extra = {}) => ({
    tagName: extra.tagName ?? 'INPUT',
    type: attrs.type ?? '',
    innerText: extra.innerText ?? '',
    value: attrs.value ?? '',
    disabled: false,
    required: false,
    labels: [],
    options: [],
    selectedOptions: [],
    getBoundingClientRect: () => ({ width: 120, height: 32 }),
    closest: () => null,
    setAttribute(key, val) { attrs[key] = val; },
    getAttribute(key) { return attrs[key] ?? null; },
    ...extra,
  });
  const domElements = [
    makeElement({ type: 'text', name: 'user_login-secret-hint', autocomplete: 'username', placeholder: 'Enter username' }),
    makeElement({ type: 'password', name: 'password' }),
    makeElement({ type: 'submit', value: 'Sign in' }),
  ];
  const prevDoc = globalThis.document;
  const prevStyle = globalThis.getComputedStyle;
  const prevLocation = globalThis.location;
  globalThis.document = {
    title: 'Sign in',
    images: [],
    body: { innerText: 'Sign in', checkVisibility: () => true },
    getElementById: () => null,
    querySelectorAll: (selector) => (selector === '[data-autoqa-ref]' ? [] : domElements),
  };
  globalThis.getComputedStyle = () => ({ visibility: 'visible', display: 'block' });
  globalThis.location = { href: 'http://localhost:8080/login' };

  page.evaluate = async (callback, arg) => callback(arg);
  page.waitForLoadState = async () => {};
  page.locator = () => ({
    async evaluate() {
      return { type: 'password', text: 'Password password', loginUrl: null, linkUrl: null, credentialField: true };
    },
    async fill() {},
    async count() { return 1; },
    async ariaSnapshot() { return ''; },
  });
  try {
    const started = await manager.start({ url: 'http://localhost:8080/login', mode: 'local', profile: 'guided' });
    const session = manager.session(started.session_id);
    session.secrets.add('secret-hint');
    const observed = await manager.observe(session);
    assert.equal(observed.elements[0].name, 'user_login-[redacted]');
    assert.equal(observed.elements[0].autocomplete, 'username');
    assert.equal(observed.elements[1].name, 'password');
    assert.equal(observed.elements[2].label, 'Sign in');
    await assert.rejects(
      manager.act(started.session_id, { tool: 'fill', id: observed.elements[1].id, value: 'attempted-password' }),
      /configured test credential/,
    );
  } finally {
    globalThis.document = prevDoc;
    globalThis.getComputedStyle = prevStyle;
    globalThis.location = prevLocation;
    await manager.shutdown();
  }
});

test('guided screenshots remain enabled on pages with password fields while masking password inputs', async () => {
  const { manager, page } = browserFixture();
  const maskedSelectors = [];
  page.waitForLoadState = async () => {};
  page.locator = (selector) => ({
    selector,
    async count() { return selector === 'input[type="password"]' ? 1 : 0; },
    async ariaSnapshot() { return ''; },
  });
  page.getByText = (text) => ({ text });
  page.screenshot = async (options) => {
    for (const loc of options.mask ?? []) {
      if (loc?.selector) maskedSelectors.push(loc.selector);
    }
    return Buffer.from('fake-png');
  };
  try {
    const started = await manager.start({ url: 'http://localhost:8080/login', mode: 'local', profile: 'guided' });
    const session = manager.session(started.session_id);
    assert.equal(await manager.mayCapture(session), true);
    const filename = await manager.preview(session);
    assert.match(filename, /^browser-[a-z0-9-]+-preview-\d+\.png$/);
    assert.ok(maskedSelectors.includes('input[type="password"]'));
  } finally {
    await manager.shutdown();
  }
});

test('browser supports multiple concurrent isolated sessions without closing the shared browser early', async () => {
  let launches = 0;
  let browserCloses = 0;
  let contextSeq = 0;

  function makePage() {
    return {
      currentUrl: 'about:blank',
      url() { return this.currentUrl; },
      on() {},
      mainFrame() { return this; },
      async goto(url) { this.currentUrl = url; },
      async evaluate(callback, { epoch }) {
        return { url: this.currentUrl, title: 'App', text: 'Body', elements: [{ id: `e${epoch}-1`, tag: 'button', role: 'button', label: 'Go', text: 'Go', type: '' }] };
      },
      locator() {
        return {
          async count() { return 0; },
          async ariaSnapshot() { return ''; },
        };
      },
      async waitForLoadState() {},
      async screenshot() { return Buffer.from('fake-png'); },
    };
  }

  const chromium = {
    executablePath: () => process.execPath,
    async launch() {
      launches += 1;
      return {
        async newContext() {
          const cid = ++contextSeq;
          const page = makePage();
          return {
            cid,
            closed: false,
            setDefaultTimeout() {},
            setDefaultNavigationTimeout() {},
            async newPage() { return page; },
            async route() {},
            async routeWebSocket() {},
            on() {},
            tracing: { async start() {}, async stop() {} },
            async close() { this.closed = true; },
          };
        },
        async close() { browserCloses += 1; },
      };
    },
  };

  const manager = new BrowserManager({
    chromium,
    policy: createTargetPolicy({ localTargets: parseLocalTargets('http://localhost:8080') }),
    evidenceDir: join(tmpdir(), 'autoqa-browser-concurrency-evidence'),
    maxSessions: 2,
  });

  try {
    const healthBefore = await manager.health();
    assert.equal(healthBefore.max_sessions, 2);

    const [s1, s2] = await Promise.all([
      manager.start({ url: 'http://localhost:8080/user-a', mode: 'local', profile: 'guided' }),
      manager.start({ url: 'http://localhost:8080/user-b', mode: 'local', profile: 'guided' }),
    ]);

    assert.equal(launches, 1);
    assert.notEqual(s1.session_id, s2.session_id);
    assert.notEqual(manager.session(s1.session_id).context.cid, manager.session(s2.session_id).context.cid);

    // 3rd concurrent session must be cleanly rejected with 409.
    await assert.rejects(
      manager.start({ url: 'http://localhost:8080/user-c', mode: 'local', profile: 'guided' }),
      /up to 2 concurrent sessions/,
    );

    // Closing user 1's guided session MUST NOT close the shared Chromium browser while user 2 is active.
    await manager.close(s1.session_id);
    assert.equal(browserCloses, 0);
    assert.equal(manager.sessions.size, 1);

    // Closing the final active guided session closes the shared browser cleanly.
    await manager.close(s2.session_id);
    assert.equal(browserCloses, 1);
    assert.equal(manager.sessions.size, 0);
  } finally {
    await manager.shutdown();
  }
});
