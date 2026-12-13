const test = require('node:test');
const assert = require('node:assert/strict');
const {
    PRODUCTION_SERVER_URL,
    ENV_SERVER_URL_VAR,
    validateServerUrl,
    resolveServerUrl,
} = require('../../src/main/server-url');

test('PRODUCTION_SERVER_URL matches production TRACE Agentic URL', () => {
    assert.equal(PRODUCTION_SERVER_URL, 'https://trace-agentic.southeastasia.cloudapp.azure.com');
    const result = validateServerUrl(PRODUCTION_SERVER_URL);
    assert.equal(result.ok, true);
    assert.equal(result.url, PRODUCTION_SERVER_URL);
    assert.equal(result.origin, PRODUCTION_SERVER_URL);
});

test('validateServerUrl accepts valid https URLs and strips trailing slash', () => {
    const res = validateServerUrl('  https://trace.example.com/  ');
    assert.equal(res.ok, true);
    assert.equal(res.url, 'https://trace.example.com');
    assert.equal(res.origin, 'https://trace.example.com');
});

test('validateServerUrl accepts http ONLY for localhost and 127.0.0.1', () => {
    const localIp = validateServerUrl('http://127.0.0.1:8000/');
    assert.equal(localIp.ok, true);
    assert.equal(localIp.url, 'http://127.0.0.1:8000');
    assert.equal(localIp.origin, 'http://127.0.0.1:8000');

    const localHost = validateServerUrl('http://localhost:8080');
    assert.equal(localHost.ok, true);
    assert.equal(localHost.url, 'http://localhost:8080');
});

test('validateServerUrl rejects http for non-loopback and trick hostnames', () => {
    for (const bad of [
        'http://trace-agentic.southeastasia.cloudapp.azure.com',
        'http://192.168.1.50:8000',
        'http://127.0.0.1.evil.com',
        'http://localhost.evil.com',
        'http://example.com',
    ]) {
        const res = validateServerUrl(bad);
        assert.equal(res.ok, false, `Expected rejection for ${bad}`);
        assert.equal(res.errorCode, 'HTTP_NOT_ALLOWED');
    }
});

test('validateServerUrl rejects unsafe schemes, credentials, queries, hashes, and empty input', () => {
    for (const bad of [
        '',
        '   ',
        'not-a-url',
        'file:///C:/Windows/System32',
        'javascript:alert(1)',
        'ftp://example.com',
        'https://user:pass@example.com',
        'https://example.com/?foo=bar',
        'https://example.com/#section',
    ]) {
        const res = validateServerUrl(bad);
        assert.equal(res.ok, false, `Expected rejection for ${bad}`);
    }
});

test('resolveServerUrl allows TRACE_SERVER_URL only when unpackaged and ignores it in packaged builds', () => {
    const prodWithEnv = resolveServerUrl({
        isPackaged: true,
        env: { [ENV_SERVER_URL_VAR]: 'http://127.0.0.1:8000' },
    });
    assert.equal(prodWithEnv.url, PRODUCTION_SERVER_URL);
    assert.equal(prodWithEnv.source, 'production');

    const devWithEnv = resolveServerUrl({
        isPackaged: false,
        env: { [ENV_SERVER_URL_VAR]: 'http://127.0.0.1:8000/' },
    });
    assert.equal(devWithEnv.url, 'http://127.0.0.1:8000');
    assert.equal(devWithEnv.origin, 'http://127.0.0.1:8000');
    assert.equal(devWithEnv.source, 'env');

    const devDefault = resolveServerUrl({ isPackaged: false, env: {} });
    assert.equal(devDefault.url, PRODUCTION_SERVER_URL);
    assert.equal(devDefault.source, 'production');

    assert.throws(
        () => resolveServerUrl({
            isPackaged: false,
            env: { [ENV_SERVER_URL_VAR]: 'http://remote.example.com' },
        }),
        /HTTP/i
    );
});
