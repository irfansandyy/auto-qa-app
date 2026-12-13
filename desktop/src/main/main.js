const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const {
    app,
    BrowserWindow,
    WebContentsView,
    dialog,
    ipcMain,
    screen,
    session,
    shell,
} = require('electron');

const { hasDisallowedDebugArgs, stripDisallowedDebugArgs } = require('./cli-security');
const { resolveServerUrl } = require('./server-url');
const { WindowStateStore } = require('./window-state');
const {
    evaluateNavigation,
    evaluateWindowOpen,
    isHttpOrHttps,
    isPermissionAllowed,
    safeParseUrl,
} = require('./navigation-policy');
const { classifyLoadError } = require('./error-classifier');
const { setupDownloadHandling } = require('./downloads');
const { buildApplicationMenu, attachContextMenu } = require('./menu');

// Reject remote-debugging / Node inspect arguments in packaged production builds:
// strip disallowed flags and relaunch cleanly so production opens with debugging off.
let isRelaunchingWithoutDebug = false;
if (app.isPackaged && hasDisallowedDebugArgs(process.argv.slice(1))) {
    isRelaunchingWithoutDebug = true;
    const cleanArgs = stripDisallowedDebugArgs(process.argv.slice(1));
    app.relaunch({
        execPath: process.env.PORTABLE_EXECUTABLE_FILE || process.execPath,
        args: cleanArgs,
    });
    app.exit(0);
}

const SESSION_PARTITION = 'persist:trace-agentic';
const RENDERER_DIR = path.resolve(__dirname, '..', 'renderer');
const LOCAL_PRELOAD_PATH = path.resolve(__dirname, '..', 'preload', 'local-preload.js');
const APP_ICON_PATH = path.resolve(__dirname, '..', '..', 'assets', 'icon.png');

const ALLOWED_LOCAL_PAGES = new Set([
    path.resolve(RENDERER_DIR, 'error.html'),
    path.resolve(RENDERER_DIR, 'about.html'),
]);

app.setName('TRACE Agentic');
if (process.platform === 'win32') {
    app.setAppUserModelId('com.traceagentic.desktop');
}

const gotSingleInstanceLock = !isRelaunchingWithoutDebug && app.requestSingleInstanceLock();
if (!gotSingleInstanceLock) {
    app.quit();
}

let serverConfig = null;
let windowStateStore = null;
let persistentSession = null;
let mainWindow = null;
let errorView = null;
let aboutWindow = null;
let lastErrorState = null;
let mainNavController = null;

function createRemoteWebPreferences() {
    return {
        nodeIntegration: false,
        contextIsolation: true,
        sandbox: true,
        webSecurity: true,
        devTools: !app.isPackaged,
        partition: SESSION_PARTITION,
        backgroundThrottling: false,
    };
}

function createLocalWebPreferences() {
    return {
        nodeIntegration: false,
        contextIsolation: true,
        sandbox: true,
        webSecurity: true,
        devTools: !app.isPackaged,
        preload: LOCAL_PRELOAD_PATH,
    };
}

function enforceProductionDevToolsLock(webContents) {
    if (!app.isPackaged) {
        return;
    }

    webContents.on('before-input-event', (event, input) => {
        const key = (input.key || '').toLowerCase();
        const isF12 = key === 'f12';
        const isDevShortcut =
            (input.control || input.meta) &&
            input.shift &&
            (key === 'i' || key === 'j' || key === 'c');
        if (isF12 || isDevShortcut) {
            event.preventDefault();
        }
    });

    webContents.on('devtools-opened', () => {
        webContents.closeDevTools();
    });
}

function syncOverlayBounds() {
    if (!mainWindow || mainWindow.isDestroyed() || !errorView) {
        return;
    }
    const [width, height] = mainWindow.getContentSize();
    errorView.setBounds({ x: 0, y: 0, width, height });
}

function hideErrorOverlay() {
    if (!mainWindow || mainWindow.isDestroyed() || !errorView) {
        return;
    }
    try {
        mainWindow.contentView.removeChildView(errorView);
        errorView.webContents.close();
    } catch {
        // Ignore if already removed.
    }
    errorView = null;
}

function showErrorOverlay(errorState) {
    if (!mainWindow || mainWindow.isDestroyed()) {
        return;
    }
    lastErrorState = errorState;

    if (!errorView) {
        errorView = new WebContentsView({
            webPreferences: createLocalWebPreferences(),
        });
        errorView.setBackgroundColor('#141F30');
        lockLocalWebContents(errorView.webContents, path.join(RENDERER_DIR, 'error.html'));
        enforceProductionDevToolsLock(errorView.webContents);
        mainWindow.contentView.addChildView(errorView);
    }
    syncOverlayBounds();
    errorView.webContents.loadFile(path.join(RENDERER_DIR, 'error.html')).catch(() => {});
}

function lockLocalWebContents(webContents, expectedHtmlPath) {
    const expectedUrl = pathToFileURL(path.resolve(expectedHtmlPath)).toString();
    webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
    webContents.on('will-navigate', (event, url) => {
        if (url !== expectedUrl) {
            event.preventDefault();
        }
    });
    webContents.on('will-redirect', (event) => {
        event.preventDefault();
    });
}

function isTrustedLocalSender(event, allowedFiles = ALLOWED_LOCAL_PAGES) {
    const sender = event?.sender;
    const frameUrl = event?.senderFrame?.url || '';
    if (!sender || sender.isDestroyed()) {
        return false;
    }

    const knownLocalSenders = [
        aboutWindow?.webContents,
        errorView?.webContents,
    ].filter(Boolean);

    if (!knownLocalSenders.includes(sender)) {
        return false;
    }

    const parsed = safeParseUrl(frameUrl);
    if (!parsed || parsed.protocol !== 'file:') {
        return false;
    }

    let resolvedFramePath;
    try {
        resolvedFramePath = path.resolve(decodeURIComponent(parsed.pathname.replace(/^\/([A-Za-z]:)/, '$1')));
    } catch {
        return false;
    }

    for (const allowedPath of allowedFiles) {
        const resolvedAllowed = path.resolve(allowedPath);
        const matches = process.platform === 'win32'
            ? resolvedFramePath.toLowerCase() === resolvedAllowed.toLowerCase()
            : resolvedFramePath === resolvedAllowed;
        if (matches) {
            return true;
        }
    }
    return false;
}

function attachRemoteNavigationGuards(webContents, { isMain = false } = {}) {
    let githubOAuthActive = false;

    const handleNavigationOrRedirect = (detailsOrEvent, maybeUrl, isRedirect) => {
        const targetUrl = typeof detailsOrEvent?.url === 'string' ? detailsOrEvent.url : maybeUrl;
        const isMainFrame = typeof detailsOrEvent?.isMainFrame === 'boolean' ? detailsOrEvent.isMainFrame : true;
        if (!isMainFrame) {
            return;
        }

        const result = evaluateNavigation({
            targetUrl,
            serverOrigin: serverConfig.origin,
            githubOAuthActive,
            isRedirect,
            currentUrl: webContents.getURL(),
        });

        githubOAuthActive = result.nextGithubOAuthActive;

        if (result.decision === 'allow') {
            return;
        }

        detailsOrEvent.preventDefault();
        if (result.decision === 'external') {
            shell.openExternal(targetUrl).catch(() => {});
        }
    };

    webContents.on('will-navigate', (event, url) => handleNavigationOrRedirect(event, url, false));
    webContents.on('will-redirect', (event, url) => handleNavigationOrRedirect(event, url, true));

    webContents.setWindowOpenHandler(({ url }) => {
        const result = evaluateWindowOpen({
            targetUrl: url,
            serverOrigin: serverConfig.origin,
        });

        if (result.decision === 'in-app-child') {
            return {
                action: 'allow',
                overrideBrowserWindowOptions: {
                    width: 1080,
                    height: 760,
                    minWidth: 640,
                    minHeight: 480,
                    backgroundColor: '#141F30',
                    title: 'TRACE Agentic',
                    icon: fs.existsSync(APP_ICON_PATH) ? APP_ICON_PATH : undefined,
                    autoHideMenuBar: true,
                    webPreferences: createRemoteWebPreferences(),
                },
            };
        }

        if (result.decision === 'external') {
            shell.openExternal(url).catch(() => {});
        }

        return { action: 'deny' };
    });

    webContents.on('did-create-window', (childWindow) => {
        childWindow.setMenuBarVisibility(false);
        attachRemoteNavigationGuards(childWindow.webContents, { isMain: false });
        attachContextMenu(childWindow.webContents);
        enforceProductionDevToolsLock(childWindow.webContents);
        childWindow.webContents.on('before-input-event', (event, input) => {
            if ((input.control || input.meta) && (input.key || '').toLowerCase() === 'w') {
                event.preventDefault();
                if (!childWindow.isDestroyed()) {
                    childWindow.close();
                }
            }
        });
    });

    if (isMain) {
        let lastLoadFailed = false;
        let firstRemoteLoad = true;

        webContents.on('did-start-loading', () => {
            lastLoadFailed = false;
        });

        webContents.on('did-finish-load', () => {
            const parsedLoaded = safeParseUrl(webContents.getURL());
            if (lastLoadFailed || !isHttpOrHttps(parsedLoaded)) {
                return;
            }
            if (firstRemoteLoad) {
                firstRemoteLoad = false;
                webContents.navigationHistory.clear();
            }
            if (parsedLoaded.origin === serverConfig.origin) {
                githubOAuthActive = false;
            }
            hideErrorOverlay();
        });

        webContents.on('did-fail-load', (_event, errorCode, errorDescription, validatedURL, isMainFrame) => {
            if (!isMainFrame) {
                return;
            }
            const classified = classifyLoadError(errorCode, errorDescription, validatedURL || serverConfig.url);
            if (!classified) {
                return;
            }
            lastLoadFailed = true;
            showErrorOverlay(classified);
        });

        webContents.on('render-process-gone', (_event, details) => {
            showErrorOverlay({
                code: -1,
                description: details?.reason || 'crashed',
                url: webContents.getURL() || serverConfig.url,
                title: 'Tampilan berhenti merespons',
                reason: 'Proses tampilan aplikasi terhenti secara tiba-tiba. Klik Coba lagi untuk memuat ulang.',
            });
        });

        mainWindow.on('unresponsive', async () => {
            if (!mainWindow || mainWindow.isDestroyed()) {
                return;
            }
            const { response } = await dialog.showMessageBox(mainWindow, {
                type: 'warning',
                buttons: ['Muat ulang', 'Tunggu'],
                defaultId: 0,
                cancelId: 1,
                title: 'TRACE Agentic tidak merespons',
                message: 'Halaman tampak tidak merespons.',
                detail: 'Anda dapat memuat ulang halaman atau menunggu proses selesai.',
            });
            if (response === 0 && mainWindow && !mainWindow.isDestroyed()) {
                mainWindow.webContents.reload();
            }
        });
    }

    return {
        resetOAuthState: () => {
            githubOAuthActive = false;
        },
    };
}

function loadServerHome() {
    if (!mainWindow || mainWindow.isDestroyed()) {
        return;
    }
    mainNavController?.resetOAuthState();
    hideErrorOverlay();
    mainWindow.loadURL(serverConfig.url).catch(() => {});
}

function loadWithSplash() {
    if (!mainWindow || mainWindow.isDestroyed()) {
        return;
    }
    mainNavController?.resetOAuthState();
    hideErrorOverlay();
    mainWindow.webContents.once('did-finish-load', () => {
        if (mainWindow && !mainWindow.isDestroyed()) {
            mainWindow.loadURL(serverConfig.url).catch(() => {});
        }
    });
    mainWindow.loadFile(path.join(RENDERER_DIR, 'loading.html')).catch(() => {
        mainWindow.loadURL(serverConfig.url).catch(() => {});
    });
}

function openAboutWindow() {
    if (aboutWindow && !aboutWindow.isDestroyed()) {
        aboutWindow.focus();
        return;
    }

    aboutWindow = new BrowserWindow({
        width: 480,
        height: 360,
        resizable: false,
        minimizable: false,
        maximizable: false,
        parent: mainWindow && !mainWindow.isDestroyed() ? mainWindow : undefined,
        modal: Boolean(mainWindow && !mainWindow.isDestroyed()),
        show: false,
        title: 'Tentang TRACE Agentic',
        backgroundColor: '#141F30',
        icon: fs.existsSync(APP_ICON_PATH) ? APP_ICON_PATH : undefined,
        autoHideMenuBar: true,
        webPreferences: createLocalWebPreferences(),
    });

    aboutWindow.setMenuBarVisibility(false);
    lockLocalWebContents(aboutWindow.webContents, path.join(RENDERER_DIR, 'about.html'));
    enforceProductionDevToolsLock(aboutWindow.webContents);
    aboutWindow.once('ready-to-show', () => {
        aboutWindow?.show();
    });
    aboutWindow.on('closed', () => {
        aboutWindow = null;
    });
    aboutWindow.loadFile(path.join(RENDERER_DIR, 'about.html')).catch(() => {});
}

async function clearSessionWithConfirmation() {
    if (!mainWindow || mainWindow.isDestroyed() || !persistentSession) {
        return { cleared: false };
    }

    const { response } = await dialog.showMessageBox(mainWindow, {
        type: 'warning',
        buttons: ['Hapus data sesi', 'Batal'],
        defaultId: 1,
        cancelId: 1,
        title: 'Hapus data sesi',
        message: 'Hapus semua data sesi login?',
        detail: 'Cookie, cache, dan penyimpanan lokal untuk TRACE Agentic akan dihapus. Anda perlu masuk kembali.',
    });

    if (response !== 0) {
        return { cleared: false };
    }

    await persistentSession.clearStorageData();
    await persistentSession.clearCache();
    loadServerHome();
    return { cleared: true };
}

function registerIpcHandlers() {
    ipcMain.handle('trace:retry-load', (event) => {
        if (!isTrustedLocalSender(event, new Set([path.join(RENDERER_DIR, 'error.html')]))) {
            throw new Error('Unauthorized IPC sender');
        }
        loadServerHome();
        return { ok: true };
    });

    ipcMain.handle('trace:get-error-state', (event) => {
        if (!isTrustedLocalSender(event, new Set([path.join(RENDERER_DIR, 'error.html')]))) {
            throw new Error('Unauthorized IPC sender');
        }
        return lastErrorState;
    });

    ipcMain.handle('trace:get-app-info', (event) => {
        if (!isTrustedLocalSender(event, new Set([path.join(RENDERER_DIR, 'about.html')]))) {
            throw new Error('Unauthorized IPC sender');
        }
        return {
            appVersion: app.getVersion(),
            serverUrl: serverConfig.url,
            electronVersion: process.versions.electron,
            chromeVersion: process.versions.chrome,
            nodeVersion: process.versions.node,
        };
    });

    ipcMain.handle('trace:close-window', (event) => {
        if (!isTrustedLocalSender(event, new Set([path.join(RENDERER_DIR, 'about.html')]))) {
            throw new Error('Unauthorized IPC sender');
        }
        const win = BrowserWindow.fromWebContents(event.sender);
        if (win && !win.isDestroyed()) {
            win.close();
        }
        return { ok: true };
    });
}

function sanitizeVisibleBounds(savedBounds) {
    if (savedBounds.x === undefined || savedBounds.y === undefined) {
        return { width: savedBounds.width, height: savedBounds.height, isMaximized: savedBounds.isMaximized };
    }

    const displays = screen.getAllDisplays();
    const isVisibleOnAnyDisplay = displays.some((display) => {
        const area = display.workArea;
        return (
            savedBounds.x + savedBounds.width > area.x + 80 &&
            savedBounds.x < area.x + area.width - 80 &&
            savedBounds.y + savedBounds.height > area.y + 80 &&
            savedBounds.y < area.y + area.height - 80
        );
    });

    if (!isVisibleOnAnyDisplay) {
        return { width: savedBounds.width, height: savedBounds.height, isMaximized: savedBounds.isMaximized };
    }
    return savedBounds;
}

function createMainWindow() {
    const savedBounds = sanitizeVisibleBounds(windowStateStore.getWindowBounds());

    mainWindow = new BrowserWindow({
        width: savedBounds.width,
        height: savedBounds.height,
        x: savedBounds.x,
        y: savedBounds.y,
        minWidth: 900,
        minHeight: 620,
        show: false,
        title: 'TRACE Agentic',
        backgroundColor: '#141F30',
        icon: fs.existsSync(APP_ICON_PATH) ? APP_ICON_PATH : undefined,
        webPreferences: createRemoteWebPreferences(),
    });

    let saveTimer = null;
    const persistBounds = () => {
        if (!mainWindow || mainWindow.isDestroyed()) {
            return;
        }
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            if (!mainWindow || mainWindow.isDestroyed()) {
                return;
            }
            const isMaximized = mainWindow.isMaximized();
            const bounds = isMaximized ? mainWindow.getNormalBounds() : mainWindow.getBounds();
            windowStateStore.setWindowBounds({
                ...bounds,
                isMaximized,
            });
        }, 250);
    };

    mainWindow.on('resize', () => {
        syncOverlayBounds();
        persistBounds();
    });
    mainWindow.on('move', persistBounds);
    mainWindow.on('maximize', () => {
        syncOverlayBounds();
        persistBounds();
    });
    mainWindow.on('unmaximize', () => {
        syncOverlayBounds();
        persistBounds();
    });
    mainWindow.on('focus', () => {
        if (mainWindow && !mainWindow.isDestroyed() && !errorView) {
            mainWindow.webContents.focus();
        }
    });

    mainWindow.once('ready-to-show', () => {
        if (!mainWindow || mainWindow.isDestroyed()) {
            return;
        }
        if (savedBounds.isMaximized) {
            mainWindow.maximize();
        }
        mainWindow.show();
    });

    mainWindow.on('closed', () => {
        clearTimeout(saveTimer);
        errorView = null;
        mainWindow = null;
    });

    mainNavController = attachRemoteNavigationGuards(mainWindow.webContents, { isMain: true });
    attachContextMenu(mainWindow.webContents);
    enforceProductionDevToolsLock(mainWindow.webContents);

    buildApplicationMenu({
        reload: () => {
            if (!mainWindow || mainWindow.isDestroyed()) return;
            if (errorView) {
                loadServerHome();
            } else {
                mainWindow.webContents.reload();
            }
        },
        goBack: () => {
            if (!mainWindow || mainWindow.isDestroyed() || errorView) return;
            if (mainWindow.webContents.navigationHistory.canGoBack()) {
                mainWindow.webContents.navigationHistory.goBack();
            }
        },
        goForward: () => {
            if (!mainWindow || mainWindow.isDestroyed() || errorView) return;
            if (mainWindow.webContents.navigationHistory.canGoForward()) {
                mainWindow.webContents.navigationHistory.goForward();
            }
        },
        goHome: () => {
            loadServerHome();
        },
        zoomIn: () => {
            if (!mainWindow || mainWindow.isDestroyed()) return;
            const current = mainWindow.webContents.getZoomLevel();
            mainWindow.webContents.setZoomLevel(Math.min(current + 0.5, 4));
        },
        zoomOut: () => {
            if (!mainWindow || mainWindow.isDestroyed()) return;
            const current = mainWindow.webContents.getZoomLevel();
            mainWindow.webContents.setZoomLevel(Math.max(current - 0.5, -4));
        },
        zoomReset: () => {
            if (!mainWindow || mainWindow.isDestroyed()) return;
            mainWindow.webContents.setZoomLevel(0);
        },
        clearSessionData: clearSessionWithConfirmation,
        openAbout: openAboutWindow,
    });

    loadWithSplash();
}

app.on('second-instance', () => {
    if (!mainWindow || mainWindow.isDestroyed()) {
        return;
    }
    if (mainWindow.isMinimized()) {
        mainWindow.restore();
    }
    mainWindow.show();
    mainWindow.focus();
});

if (gotSingleInstanceLock) {
    app.whenReady().then(() => {
        serverConfig = resolveServerUrl({ isPackaged: app.isPackaged, env: process.env });
        windowStateStore = new WindowStateStore(app.getPath('userData'));
        persistentSession = session.fromPartition(SESSION_PARTITION);

        persistentSession.setPermissionRequestHandler((webContents, permission, callback, details) => {
            const requestingUrl = details?.requestingUrl || webContents?.getURL() || '';
            callback(isPermissionAllowed({
                permission,
                requestingUrl,
                serverOrigin: serverConfig.origin,
            }));
        });

        persistentSession.setPermissionCheckHandler((webContents, permission, requestingOrigin) => {
            return isPermissionAllowed({
                permission,
                requestingUrl: requestingOrigin || webContents?.getURL() || '',
                serverOrigin: serverConfig.origin,
            });
        });

        setupDownloadHandling({
            persistentSession,
            getMainWindow: () => mainWindow,
            getAutoSaveDirForTest: () => (!app.isPackaged ? process.env.TRACE_TEST_DOWNLOAD_DIR || null : null),
        });

        registerIpcHandlers();
        createMainWindow();

        app.on('activate', () => {
            if (BrowserWindow.getAllWindows().length === 0) {
                createMainWindow();
            }
        });
    });
}

app.on('window-all-closed', () => {
    if (process.platform !== 'darwin') {
        app.quit();
    }
});
