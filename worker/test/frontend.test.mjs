import test from 'node:test';
import assert from 'node:assert/strict';
import { inspectHardening, measurePerformance, narrowViewport, summarizeFrontEnd } from '../frontend.mjs';

// Unit tests for the pure parts of frontend.mjs. They need no browser, so they
// also run where the Chromium integration tests are skipped (for example Windows).

const desktop = (overrides = {}) => ({ width: 1280, height: 800, horizontal_overflow_px: 0, ...overrides });
const mobile = (overrides = {}) => ({ width: 390, height: 844, horizontal_overflow_px: 0, ...overrides });

function fakeResponse(url, headers = {}) {
  const lower = Object.fromEntries(Object.entries(headers).map(([name, value]) => [name.toLowerCase(), value]));
  return { url: () => url, headerValue: async (name) => lower[name] ?? null };
}

test('narrow viewport matches a common phone size', () => {
  assert.deepEqual(narrowViewport, { width: 390, height: 844 });
});

test('summary of a clean page has viewports and no findings', () => {
  assert.deepEqual(summarizeFrontEnd(desktop(), mobile()), {
    viewports: {
      desktop: { width: 1280, height: 800, horizontal_overflow_px: 0 },
      mobile: { width: 390, height: 844, horizontal_overflow_px: 0 },
    },
    findings: [],
  });
});

test('summary keeps the larger count of desktop and mobile for each check', () => {
  const { findings } = summarizeFrontEnd(
    desktop({ missing_image_alt: 2, unlabeled_controls: 1 }),
    mobile({ missing_image_alt: 5, missing_page_title: 1 }),
  );

  assert.deepEqual(findings, [
    { code: 'missing_page_title', count: 1 },
    { code: 'missing_image_alt', count: 5 },
    { code: 'unlabeled_controls', count: 1 },
  ]);
});

test('summary lists findings in a stable check order', () => {
  const counts = Object.fromEntries(['low_contrast_sample', 'missing_viewport', 'unnamed_buttons', 'missing_document_language',
    'placeholder_only_controls', 'missing_main_heading'].map((code) => [code, 1]));

  assert.deepEqual(summarizeFrontEnd(desktop(counts), mobile()).findings.map(({ code }) => code), [
    'missing_viewport', 'missing_document_language', 'unnamed_buttons', 'missing_main_heading',
    'placeholder_only_controls', 'low_contrast_sample',
  ]);
});

test('summary ignores unknown codes and zero counts', () => {
  const { findings } = summarizeFrontEnd(desktop({ made_up_check: 9, missing_image_alt: 0 }), mobile());

  assert.deepEqual(findings, []);
});

test('summary prefers desktop samples and falls back to mobile samples', () => {
  const { findings } = summarizeFrontEnd(
    desktop({ missing_image_alt: 1, unnamed_buttons: 1, samples: { missing_image_alt: ['img.hero'] } }),
    mobile({ missing_image_alt: 1, unnamed_buttons: 1, samples: { missing_image_alt: ['img.mobile'], unnamed_buttons: ['button.menu'] } }),
  );

  assert.deepEqual(findings, [
    { code: 'missing_image_alt', count: 1, samples: ['img.hero'] },
    { code: 'unnamed_buttons', count: 1, samples: ['button.menu'] },
  ]);
});

test('summary omits empty or malformed samples', () => {
  const { findings } = summarizeFrontEnd(
    desktop({ missing_image_alt: 1, unlabeled_controls: 1, samples: { missing_image_alt: [], unlabeled_controls: 'input' } }),
    mobile(),
  );

  assert.deepEqual(findings, [
    { code: 'missing_image_alt', count: 1 },
    { code: 'unlabeled_controls', count: 1 },
  ]);
});

test('horizontal overflow is reported per viewport only above one pixel', () => {
  const { findings, viewports } = summarizeFrontEnd(
    desktop({ horizontal_overflow_px: 1 }),
    mobile({ horizontal_overflow_px: 120, samples: { horizontal_overflow: ['table.prices'] } }),
  );

  assert.deepEqual(findings, [{ code: 'horizontal_overflow', count: 120, viewport: 'mobile', samples: ['table.prices'] }]);
  assert.equal(viewports.desktop.horizontal_overflow_px, 1);
  assert.equal(viewports.mobile.horizontal_overflow_px, 120);
});

test('overflow on both viewports produces one finding for each, after the other checks', () => {
  const { findings } = summarizeFrontEnd(
    desktop({ horizontal_overflow_px: 40, missing_main_heading: 1 }),
    mobile({ horizontal_overflow_px: 300 }),
  );

  assert.deepEqual(findings, [
    { code: 'missing_main_heading', count: 1 },
    { code: 'horizontal_overflow', count: 40, viewport: 'desktop' },
    { code: 'horizontal_overflow', count: 300, viewport: 'mobile' },
  ]);
});

test('viewport summary does not copy check counts or samples', () => {
  const { viewports } = summarizeFrontEnd(desktop({ missing_image_alt: 3, samples: { missing_image_alt: ['img'] } }), mobile());

  assert.deepEqual(Object.keys(viewports.desktop), ['width', 'height', 'horizontal_overflow_px']);
});

test('hardening inspection recognises a well configured HTTPS response', async () => {
  const result = await inspectHardening(fakeResponse('https://shop.example/', {
    'Strict-Transport-Security': 'max-age=31536000; includeSubDomains',
    'X-Content-Type-Options': 'nosniff',
    'Content-Security-Policy': "default-src 'self'; frame-ancestors 'none'",
  }), 'https://shop.example/');

  assert.deepEqual(result, { https: true, hsts: true, nosniff: true, csp: true, frame_restriction: true });
});

test('hardening inspection reports every missing protection', async () => {
  const result = await inspectHardening(fakeResponse('https://shop.example/'), 'https://shop.example/');

  assert.deepEqual(result, { https: true, hsts: false, nosniff: false, csp: false, frame_restriction: false });
});

test('HSTS is ignored over plain HTTP', async () => {
  const result = await inspectHardening(fakeResponse('http://shop.example/', {
    'strict-transport-security': 'max-age=31536000',
  }), 'http://shop.example/');

  assert.equal(result.https, false);
  assert.equal(result.hsts, false);
});

test('HSTS needs a positive max-age', async () => {
  const cases = {
    'max-age=0': false,
    'max-age=000': false,
    'includeSubDomains': false,
    'max-age=abc': false,
    'max-age=60': true,
    'max-age="86400"': true,
    'includeSubDomains; MAX-AGE = 600 ; preload': true,
  };
  for (const [header, expected] of Object.entries(cases)) {
    const result = await inspectHardening(fakeResponse('https://shop.example/', { 'strict-transport-security': header }), 'https://shop.example/');
    assert.equal(result.hsts, expected, header);
  }
});

test('nosniff must be exactly nosniff, ignoring case and spaces', async () => {
  for (const [header, expected] of [[' NoSniff ', true], ['nosniff', true], ['sniff', false], ['nosniff, nosniff', false]]) {
    const result = await inspectHardening(fakeResponse('https://shop.example/', { 'x-content-type-options': header }), 'https://shop.example/');
    assert.equal(result.nosniff, expected, header);
  }
});

test('a blank Content-Security-Policy does not count', async () => {
  const result = await inspectHardening(fakeResponse('https://shop.example/', { 'content-security-policy': '   ' }), 'https://shop.example/');

  assert.equal(result.csp, false);
});

test('framing is restricted by X-Frame-Options or a non-wildcard frame-ancestors', async () => {
  const cases = [
    [{ 'x-frame-options': 'DENY' }, true],
    [{ 'x-frame-options': ' sameorigin ' }, true],
    [{ 'x-frame-options': 'ALLOW-FROM https://a.example' }, false],
    [{ 'content-security-policy': "frame-ancestors 'self'" }, true],
    [{ 'content-security-policy': "default-src 'self'; FRAME-ANCESTORS https://partner.example" }, true],
    [{ 'content-security-policy': 'frame-ancestors *' }, false],
    [{ 'content-security-policy': "frame-ancestors 'self' *" }, false],
    [{ 'content-security-policy': 'frame-ancestors' }, false],
    [{ 'content-security-policy': "default-src 'self'" }, false],
  ];
  for (const [headers, expected] of cases) {
    const result = await inspectHardening(fakeResponse('https://shop.example/', headers), 'https://shop.example/');
    assert.equal(result.frame_restriction, expected, JSON.stringify(headers));
  }
});

test('hardening is only inspected for the response of the requested page', async () => {
  const headers = { 'x-content-type-options': 'nosniff' };

  assert.equal(await inspectHardening(null, 'https://shop.example/'), null);
  assert.equal(await inspectHardening(fakeResponse('https://shop.example/login', headers), 'https://shop.example/'), null);
  assert.equal(await inspectHardening(fakeResponse('https://other.example/', headers), 'https://shop.example/'), null);
});

test('the page URL fragment is ignored when matching the response', async () => {
  const result = await inspectHardening(fakeResponse('https://shop.example/cart', { 'x-content-type-options': 'nosniff' }), 'https://shop.example/cart#summary');

  assert.equal(result.nosniff, true);
});

async function withPerformance(entries, run) {
  const original = Object.getOwnPropertyDescriptor(globalThis, 'performance');
  Object.defineProperty(globalThis, 'performance', {
    configurable: true,
    value: { getEntriesByType: (type) => entries[type] ?? [] },
  });
  try {
    return await run({ evaluate: async (fn) => fn() });
  } finally {
    Object.defineProperty(globalThis, 'performance', original);
  }
}

test('performance summary rounds timings and totals transfer size', async () => {
  const result = await withPerformance({
    navigation: [{ responseStart: 120.4, domContentLoadedEventEnd: 845.6 }],
    resource: [{ transferSize: 1000 }, { transferSize: 2500 }, { transferSize: Number.NaN }],
  }, measurePerformance);

  assert.deepEqual(result, { response_start_ms: 120, dom_content_loaded_ms: 846, resource_count: 3, measured_transfer_bytes: 3500 });
});

test('performance summary is null without a navigation entry', async () => {
  assert.equal(await withPerformance({ navigation: [] }, measurePerformance), null);
});

test('unfinished navigation timings are reported as null', async () => {
  const result = await withPerformance({ navigation: [{ responseStart: 0, domContentLoadedEventEnd: 0 }] }, measurePerformance);

  assert.deepEqual(result, { response_start_ms: null, dom_content_loaded_ms: null, resource_count: 0, measured_transfer_bytes: 0 });
});

test('performance summary counts at most 400 resources', async () => {
  const resource = Array.from({ length: 450 }, () => ({ transferSize: 10 }));
  const result = await withPerformance({ navigation: [{ responseStart: 5, domContentLoadedEventEnd: 9 }], resource }, measurePerformance);

  assert.equal(result.resource_count, 400);
  assert.equal(result.measured_transfer_bytes, 4000);
});
