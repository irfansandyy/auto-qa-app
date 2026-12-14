const {
    UPDATE_STARTUP_DELAY_MS,
    UPDATE_CHECK_INTERVAL_MS,
    isUpdaterEnabled,
    initialUpdateStatus,
    isBusyState,
    buildStatus,
    buildRestartPrompt,
} = require('./update-policy');

function unrefTimer(timer) {
    if (timer && typeof timer.unref === 'function') {
        timer.unref();
    }
    return timer;
}

function defaultResolveAutoUpdater() {
    return require('electron-updater').autoUpdater;
}

/**
 * Create the auto-update controller for the main process.
 *
 * Uses electron-updater on packaged Windows builds (NSIS). Update failures are
 * logged and reflected in the status but never block the app or web UI.
 *
 * @param {object} options
 * @param {boolean} options.isPackaged
 * @param {string} options.platform
 * @param {string} [options.currentVersion]
 * @param {Electron.AutoUpdater} [options.autoUpdater]
 * @param {() => Electron.AutoUpdater} [options.loadAutoUpdater]
 * @param {Electron.Dialog} [options.dialog]
 * @param {() => Electron.BrowserWindow | null} [options.getMainWindow]
 * @param {(status: object) => void} [options.onStatus]
 * @param {{ warn?: Function, error?: Function, info?: Function }} [options.logger]
 * @param {number} [options.startupDelayMs]
 * @param {number} [options.checkIntervalMs]
 * @param {Function} [options.setTimeoutFn]
 * @param {Function} [options.clearTimeoutFn]
 * @param {Function} [options.setIntervalFn]
 * @param {Function} [options.clearIntervalFn]
 */
function createAutoUpdaterController({
    isPackaged,
    platform,
    currentVersion = null,
    autoUpdater = null,
    loadAutoUpdater = defaultResolveAutoUpdater,
    dialog = null,
    getMainWindow = () => null,
    onStatus = () => {},
    logger = console,
    startupDelayMs = UPDATE_STARTUP_DELAY_MS,
    checkIntervalMs = UPDATE_CHECK_INTERVAL_MS,
    setTimeoutFn = setTimeout,
    clearTimeoutFn = clearTimeout,
    setIntervalFn = setInterval,
    clearIntervalFn = clearInterval,
} = {}) {
    const enabled = isUpdaterEnabled({ isPackaged, platform });
    let status = initialUpdateStatus({ isPackaged, platform, currentVersion });

    let updater = autoUpdater;
    let initialized = false;
    let started = false;
    let startupTimer = null;
    let intervalTimer = null;
    let checkInFlight = false;
    let pendingVersion = null;
    let promptedVersion = null;
    let prompting = false;
    let listeners = [];

    function log(level, message, error) {
        const fn = logger && typeof logger[level] === 'function' ? logger[level] : null;
        if (!fn) {
            return;
        }
        if (error) {
            fn.call(logger, `[updater] ${message}`, error);
        } else {
            fn.call(logger, `[updater] ${message}`);
        }
    }

    function setStatus(nextStatus) {
        status = nextStatus;
        try {
            onStatus({ ...status });
        } catch (error) {
            log('warn', 'Failed to publish updater status', error);
        }
        return { ...status };
    }

    function handleCheckingForUpdate() {
        if (status.state === 'downloaded' || status.state === 'downloading') {
            return;
        }
        setStatus(buildStatus({ state: 'checking', currentVersion }));
    }

    function handleUpdateAvailable(info) {
        pendingVersion = info?.version || pendingVersion;
        setStatus(buildStatus({
            state: 'downloading',
            currentVersion,
            version: pendingVersion,
            percent: 0,
        }));
    }

    function handleUpdateNotAvailable() {
        pendingVersion = null;
        setStatus(buildStatus({ state: 'up-to-date', currentVersion }));
    }

    function handleDownloadProgress(progress) {
        if (status.state === 'downloaded') {
            return;
        }
        setStatus(buildStatus({
            state: 'downloading',
            currentVersion,
            version: pendingVersion,
            percent: progress?.percent,
        }));
    }

    function handleUpdateDownloaded(info) {
        const version = info?.version || pendingVersion || null;
        pendingVersion = version;
        setStatus(buildStatus({ state: 'downloaded', currentVersion, version, percent: 100 }));
        promptRestart(version);
    }

    function handleError(error) {
        log('warn', 'Update check failed', error);
        if (status.state === 'downloaded') {
            return;
        }
        setStatus(buildStatus({ state: 'error', currentVersion, error }));
    }

    async function promptRestart(version) {
        if (!dialog || prompting) {
            return;
        }
        if (version && promptedVersion === version) {
            return;
        }

        prompting = true;
        try {
            const options = buildRestartPrompt(version);
            const win = typeof getMainWindow === 'function' ? getMainWindow() : null;
            const canAttachWindow = win && typeof win.isDestroyed === 'function' && !win.isDestroyed();
            const result = canAttachWindow
                ? await dialog.showMessageBox(win, options)
                : await dialog.showMessageBox(options);

            if (version) {
                promptedVersion = version;
            }

            if (result && result.response === 0) {
                log('info', 'User accepted restart; installing update');
                updater.quitAndInstall(false, true);
            }
        } catch (error) {
            log('warn', 'Failed to show update restart prompt', error);
        } finally {
            prompting = false;
        }
    }

    function ensureInitialized() {
        if (!enabled) {
            return false;
        }
        if (initialized) {
            return true;
        }

        try {
            if (!updater) {
                updater = loadAutoUpdater();
            }
        } catch (error) {
            log('error', 'Failed to load electron-updater', error);
            setStatus(buildStatus({
                state: 'error',
                currentVersion,
                error: 'Modul pembaruan tidak tersedia.',
            }));
            return false;
        }

        if (!updater) {
            log('error', 'electron-updater returned no instance');
            setStatus(buildStatus({
                state: 'error',
                currentVersion,
                error: 'Modul pembaruan tidak tersedia.',
            }));
            return false;
        }

        updater.autoDownload = true;
        updater.autoInstallOnAppQuit = true;
        updater.allowPrerelease = false;
        updater.allowDowngrade = false;

        listeners = [
            ['checking-for-update', handleCheckingForUpdate],
            ['update-available', handleUpdateAvailable],
            ['update-not-available', handleUpdateNotAvailable],
            ['download-progress', handleDownloadProgress],
            ['update-downloaded', handleUpdateDownloaded],
            ['error', handleError],
        ];
        for (const [eventName, handler] of listeners) {
            updater.on(eventName, handler);
        }

        initialized = true;
        return true;
    }

    function start() {
        if (!enabled || started) {
            return;
        }
        if (!ensureInitialized()) {
            return;
        }

        started = true;
        startupTimer = unrefTimer(setTimeoutFn(() => {
            startupTimer = null;
            checkForUpdates({ manual: false });
        }, startupDelayMs));

        intervalTimer = unrefTimer(setIntervalFn(() => {
            if (status.state === 'downloaded' || isBusyState(status.state)) {
                return;
            }
            checkForUpdates({ manual: false });
        }, checkIntervalMs));
    }

    function stop() {
        if (startupTimer) {
            clearTimeoutFn(startupTimer);
            startupTimer = null;
        }
        if (intervalTimer) {
            clearIntervalFn(intervalTimer);
            intervalTimer = null;
        }
        if (initialized && updater && typeof updater.removeListener === 'function') {
            for (const [eventName, handler] of listeners) {
                updater.removeListener(eventName, handler);
            }
        }
        listeners = [];
        initialized = false;
        started = false;
    }

    async function checkForUpdates({ manual = false } = {}) {
        if (!enabled) {
            if (manual) {
                setStatus(initialUpdateStatus({ isPackaged, platform, currentVersion }));
            }
            return { ...status };
        }
        if (!ensureInitialized()) {
            return { ...status };
        }
        if (checkInFlight || status.state === 'downloaded') {
            return { ...status };
        }
        if (!manual && isBusyState(status.state)) {
            return { ...status };
        }
        if (status.state === 'downloading') {
            return { ...status };
        }

        checkInFlight = true;
        setStatus(buildStatus({ state: 'checking', currentVersion }));
        try {
            await updater.checkForUpdates();
        } catch (error) {
            handleError(error);
        } finally {
            checkInFlight = false;
        }
        return { ...status };
    }

    return {
        start,
        stop,
        checkForUpdates,
        getStatus: () => ({ ...status }),
        isEnabled: () => enabled,
    };
}

module.exports = {
    createAutoUpdaterController,
};
