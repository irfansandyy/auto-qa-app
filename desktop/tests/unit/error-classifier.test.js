const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { classifyLoadError } = require('../../src/main/error-classifier');

test('classifyLoadError ignores ERR_ABORTED (-3) and maps network/TLS failures in Indonesian', () => {
    assert.equal(classifyLoadError(-3, 'ERR_ABORTED', 'http://127.0.0.1:8000'), null);

    const dns = classifyLoadError(-105, 'ERR_NAME_NOT_RESOLVED', 'https://bad.invalid');
    assert.ok(dns);
    assert.match(dns.title, /DNS/i);

    const refused = classifyLoadError(-102, 'ERR_CONNECTION_REFUSED', 'http://127.0.0.1:8000');
    assert.ok(refused);
    assert.match(refused.title, /ditolak/i);

    const timeout = classifyLoadError(-7, 'ERR_TIMED_OUT', 'https://trace-agentic.southeastasia.cloudapp.azure.com');
    assert.ok(timeout);
    assert.match(timeout.title, /Waktu/i);

    const cert = classifyLoadError(-202, 'ERR_CERT_AUTHORITY_INVALID', 'https://selfsigned.local');
    assert.ok(cert);
    assert.match(cert.title, /Sertifikat/i);
});

test('error.html keeps Coba lagi button and has no server-settings button', () => {
    const errorHtml = fs.readFileSync(
        path.resolve(__dirname, '../../src/renderer/error.html'),
        'utf8'
    );
    assert.match(errorHtml, /id="btn-retry"/);
    assert.match(errorHtml, /Coba lagi/);
    assert.doesNotMatch(errorHtml, /btn-settings|Ubah alamat server/);
});
