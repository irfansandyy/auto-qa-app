const test = require('node:test');
const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const { createAutoUpdaterController } = require('../../src/main/updater');

class FakeUpdater extends EventEmitter {
    constructor() {
        super();
        this.autoDownload = false;
        this.autoInstallOnAppQuit = false;
        this.allowPrerelease = true;
        this.allowDowngrade = true;
        this.checkCalls = 0;
        this.quitCalls = [];
        this.checkImpl = null;
    }

    async checkForUpdates() {
        this.checkCalls += 1;
        this.emit('checking-for-update');
        if (this.checkImpl) {
            return this.checkImpl();
        }
        return null;
    }

    quitAndInstall(...args) {
        this.quitCalls.push(args);
    }
}

function createFakeTimers() {
    const timers = [];
    function makeTimer(type, fn, ms) {
        const timer = {
            type,
            fn,
            ms,
            cleared: false,
            unref() {
                return this;
            },
        };
        timers.push(timer);
        return timer;
    }
    return {
        timers,
        setTimeoutFn: (fn, ms) => makeTimer('timeout', fn, ms),
        clearTimeoutFn: (timer) => {
            timer.cleared = true;
        },
        setIntervalFn: (fn, ms) => makeTimer('interval', fn, ms),
        clearIntervalFn: (timer) => {
            timer.cleared = true;
        },
    };
}

function createFakeDialog(response = 1) {
    const calls = [];
    return {
        calls,
        response,
        showMessageBox: async (...args) => {
            calls.push(args);
            return { response: typeof response === 'function' ? response() : response };
        },
    };
}

function flushPromises() {
    return new Promise((resolve) => setImmediate(resolve));
}

test('updater stays disabled and never loads electron-updater outside packaged Windows', async () => {
    let loaded = false;
    const timers = createFakeTimers();
    const statuses = [];
    const controller = createAutoUpdaterController({
        isPackaged: false,
        platform: 'win32',
        currentVersion: '1.1.0',
        loadAutoUpdater: () => {
            loaded = true;
            return new FakeUpdater();
        },
        onStatus: (status) => statuses.push(status),
        ...timers,
    });

    assert.equal(controller.isEnabled(), false);
    controller.start();
    assert.equal(loaded, false);
    assert.equal(timers.timers.length, 0);

    const result = await controller.checkForUpdates({ manual: true });
    assert.equal(result.state, 'disabled');
    assert.equal(loaded, false);
    assert.equal(statuses.at(-1).state, 'disabled');
});

test('updater configures electron-updater, schedules checks, and stops cleanly', async () => {
    const updater = new FakeUpdater();
    const timers = createFakeTimers();
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        logger: { info() {}, warn() {}, error() {} },
        ...timers,
    });

    controller.start();
    assert.equal(updater.autoDownload, true);
    assert.equal(updater.autoInstallOnAppQuit, true);
    assert.equal(updater.allowPrerelease, false);
    assert.equal(updater.allowDowngrade, false);
    assert.equal(timers.timers.length, 2);

    updater.checkImpl = () => {
        updater.emit('update-not-available', { version: '1.1.0' });
    };

    const [startupTimer, intervalTimer] = timers.timers;
    startupTimer.fn();
    await flushPromises();
    assert.equal(updater.checkCalls, 1);
    assert.equal(controller.getStatus().state, 'up-to-date');

    controller.stop();
    assert.equal(intervalTimer.cleared, true);
    assert.equal(updater.listenerCount('update-downloaded'), 0);
});

test('stop clears a pending startup check timer', () => {
    const updater = new FakeUpdater();
    const timers = createFakeTimers();
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        logger: { info() {}, warn() {}, error() {} },
        ...timers,
    });

    controller.start();
    controller.stop();
    assert.equal(timers.timers.every((timer) => timer.cleared), true);
    assert.equal(updater.checkCalls, 0);
});

test('update flow downloads, prompts once per version, and installs on restart', async () => {
    const updater = new FakeUpdater();
    const dialog = createFakeDialog(0);
    const timers = createFakeTimers();
    const statuses = [];
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        dialog,
        getMainWindow: () => null,
        onStatus: (status) => statuses.push(status),
        logger: { info() {}, warn() {}, error() {} },
        ...timers,
    });

    updater.checkImpl = () => {
        updater.emit('update-available', { version: '1.2.0' });
        updater.emit('download-progress', { percent: 53.7 });
    };

    const afterCheck = await controller.checkForUpdates({ manual: true });
    assert.equal(afterCheck.state, 'downloading');
    assert.equal(afterCheck.percent, 54);
    assert.match(afterCheck.message, /1\.2\.0/);

    updater.emit('update-downloaded', { version: '1.2.0' });
    await flushPromises();

    assert.equal(dialog.calls.length, 1);
    assert.deepEqual(dialog.calls[0][0].buttons, ['Restart sekarang', 'Nanti']);
    assert.equal(controller.getStatus().state, 'downloaded');
    assert.deepEqual(updater.quitCalls, [[false, true]]);

    // Prompt is not repeated for the same downloaded version.
    updater.emit('update-downloaded', { version: '1.2.0' });
    await flushPromises();
    assert.equal(dialog.calls.length, 1);

    // Manual checks return the downloaded status without re-checking.
    const downloaded = await controller.checkForUpdates({ manual: true });
    assert.equal(downloaded.state, 'downloaded');
    assert.equal(updater.checkCalls, 1);
    assert.ok(statuses.some((status) => status.state === 'downloaded'));
});

test('declining restart keeps the update pending and does not quit', async () => {
    const updater = new FakeUpdater();
    const dialog = createFakeDialog(1);
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        dialog,
        logger: { info() {}, warn() {}, error() {} },
        ...createFakeTimers(),
    });

    controller.start();
    updater.emit('update-available', { version: '1.2.0' });
    updater.emit('update-downloaded', { version: '1.2.0' });
    await flushPromises();

    assert.equal(dialog.calls.length, 1);
    assert.deepEqual(updater.quitCalls, []);
    assert.equal(controller.getStatus().state, 'downloaded');
});

test('check failures are reported in status and never throw', async () => {
    const updater = new FakeUpdater();
    updater.checkImpl = () => {
        const error = new Error('net::ERR_INTERNET_DISCONNECTED');
        updater.emit('error', error);
        throw error;
    };
    const warnings = [];
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        logger: { info() {}, warn: (...args) => warnings.push(args), error() {} },
        ...createFakeTimers(),
    });

    const status = await controller.checkForUpdates({ manual: true });
    assert.equal(status.state, 'error');
    assert.match(status.message, /koneksi internet/i);
    assert.ok(warnings.length > 0);
});

test('periodic checks skip while downloading or after download', async () => {
    const updater = new FakeUpdater();
    const timers = createFakeTimers();
    const controller = createAutoUpdaterController({
        isPackaged: true,
        platform: 'win32',
        currentVersion: '1.1.0',
        autoUpdater: updater,
        logger: { info() {}, warn() {}, error() {} },
        ...timers,
    });

    controller.start();
    updater.emit('update-available', { version: '1.2.0' });
    const intervalTimer = timers.timers[1];
    intervalTimer.fn();
    await flushPromises();
    assert.equal(updater.checkCalls, 0);

    updater.emit('update-downloaded', { version: '1.2.0' });
    await flushPromises();
    intervalTimer.fn();
    await flushPromises();
    assert.equal(updater.checkCalls, 0);
});
