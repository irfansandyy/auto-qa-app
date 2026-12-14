const test = require('node:test');
const assert = require('node:assert/strict');
const {
    isUpdaterEnabled,
    initialUpdateStatus,
    isBusyState,
    normalizeProgressPercent,
    describeUpdateError,
    buildStatus,
    buildRestartPrompt,
} = require('../../src/main/update-policy');

test('isUpdaterEnabled only enables packaged Windows builds', () => {
    assert.equal(isUpdaterEnabled({ isPackaged: true, platform: 'win32' }), true);
    assert.equal(isUpdaterEnabled({ isPackaged: false, platform: 'win32' }), false);
    assert.equal(isUpdaterEnabled({ isPackaged: true, platform: 'linux' }), false);
    assert.equal(isUpdaterEnabled({ isPackaged: true, platform: 'darwin' }), false);
});

test('initialUpdateStatus returns disabled outside packaged Windows', () => {
    const disabled = initialUpdateStatus({
        isPackaged: false,
        platform: 'win32',
        currentVersion: '1.1.0',
    });
    assert.equal(disabled.state, 'disabled');
    assert.match(disabled.message, /Windows/);

    const enabled = initialUpdateStatus({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
    });
    assert.equal(enabled.state, 'idle');
    assert.match(enabled.message, /1\.1\.0/);
});

test('progress helpers clamp and detect busy states', () => {
    assert.equal(normalizeProgressPercent(42.6), 43);
    assert.equal(normalizeProgressPercent(-5), 0);
    assert.equal(normalizeProgressPercent(150), 100);
    assert.equal(normalizeProgressPercent('nope'), 0);
    assert.equal(isBusyState('checking'), true);
    assert.equal(isBusyState('downloading'), true);
    assert.equal(isBusyState('idle'), false);
    assert.equal(isBusyState('downloaded'), false);
});

test('describeUpdateError maps network failures and trims long messages', () => {
    assert.match(describeUpdateError(new Error('net::ERR_INTERNET_DISCONNECTED')), /koneksi internet/i);
    assert.match(describeUpdateError('getaddrinfo ENOTFOUND github.com'), /koneksi internet/i);
    assert.match(describeUpdateError('HttpError: 404 latest.yml not found'), /belum tersedia/i);
    assert.equal(describeUpdateError(''), 'Terjadi kesalahan saat memeriksa pembaruan.');
    const long = describeUpdateError('x'.repeat(500));
    assert.ok(long.length <= 160);
});

test('buildStatus generates Indonesian messages for every state', () => {
    assert.match(buildStatus({ state: 'checking' }).message, /Memeriksa pembaruan/);

    const downloading = buildStatus({
        state: 'downloading',
        currentVersion: '1.1.0',
        version: '1.2.0',
        percent: 75.4,
    });
    assert.equal(downloading.state, 'downloading');
    assert.equal(downloading.percent, 75);
    assert.match(downloading.message, /1\.2\.0 \(75%\)/);

    const downloaded = buildStatus({ state: 'downloaded', version: '1.2.0' });
    assert.equal(downloaded.percent, 100);
    assert.match(downloaded.message, /1\.2\.0 siap dipasang/);

    const upToDate = buildStatus({ state: 'up-to-date', currentVersion: '1.1.0' });
    assert.match(upToDate.message, /versi terbaru \(1\.1\.0\)/);

    const failed = buildStatus({ state: 'error', currentVersion: '1.1.0', error: 'ETIMEDOUT' });
    assert.equal(failed.state, 'error');
    assert.match(failed.message, /Gagal memeriksa pembaruan: .*koneksi internet/i);
});

test('buildRestartPrompt offers restart now or later', () => {
    const prompt = buildRestartPrompt('1.2.0');
    assert.deepEqual(prompt.buttons, ['Restart sekarang', 'Nanti']);
    assert.equal(prompt.defaultId, 0);
    assert.equal(prompt.cancelId, 1);
    assert.match(prompt.message, /1\.2\.0/);
});
