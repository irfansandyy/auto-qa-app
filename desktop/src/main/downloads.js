const path = require('node:path');
const { app, Notification, shell } = require('electron');

function buildFileFilters(filename) {
    const ext = path.extname(filename || '').toLowerCase();
    if (ext === '.md') {
        return [
            { name: 'Laporan Markdown', extensions: ['md'] },
            { name: 'Semua Berkas', extensions: ['*'] },
        ];
    }
    if (ext === '.json') {
        return [
            { name: 'Diagnostik JSON', extensions: ['json'] },
            { name: 'Semua Berkas', extensions: ['*'] },
        ];
    }
    if (ext === '.zip') {
        return [
            { name: 'Trace Playwright (ZIP)', extensions: ['zip'] },
            { name: 'Semua Berkas', extensions: ['*'] },
        ];
    }
    if (ext === '.png') {
        return [
            { name: 'Gambar PNG', extensions: ['png'] },
            { name: 'Semua Berkas', extensions: ['*'] },
        ];
    }
    return [{ name: 'Semua Berkas', extensions: ['*'] }];
}

function showDownloadNotification(title, body, filePath = null) {
    if (!Notification.isSupported()) {
        return;
    }
    const notification = new Notification({
        title,
        body,
    });
    if (filePath) {
        notification.on('click', () => {
            shell.showItemInFolder(filePath);
        });
    }
    notification.show();
}

/**
 * Register the `will-download` handler on the persistent TRACE session.
 * Shows a native Save As dialog with the server-provided filename, updates
 * the main window taskbar progress bar, and notifies on completion or failure.
 *
 * @param {object} options
 * @param {Electron.Session} options.persistentSession
 * @param {() => Electron.BrowserWindow | null} options.getMainWindow
 * @param {() => string | null} [options.getAutoSaveDirForTest]
 * @param {(event: object) => void} [options.onDownloadEvent]
 */
function setupDownloadHandling({
    persistentSession,
    getMainWindow,
    getAutoSaveDirForTest = () => null,
    onDownloadEvent = () => {},
}) {
    const activeDownloads = new Map();

    const updateProgressBar = () => {
        const win = getMainWindow();
        if (!win || win.isDestroyed()) {
            return;
        }
        if (activeDownloads.size === 0) {
            win.setProgressBar(-1);
            return;
        }

        let totalBytes = 0;
        let receivedBytes = 0;
        let hasUnknownTotal = false;

        for (const info of activeDownloads.values()) {
            if (info.total > 0) {
                totalBytes += info.total;
                receivedBytes += info.received;
            } else {
                hasUnknownTotal = true;
            }
        }

        if (totalBytes > 0 && !hasUnknownTotal) {
            win.setProgressBar(Math.min(1, Math.max(0, receivedBytes / totalBytes)));
        } else {
            // Indeterminate taskbar progress for chunked responses (e.g. report.md / guided-trace JSON)
            win.setProgressBar(2);
        }
    };

    persistentSession.on('will-download', (event, item) => {
        const rawFilename = item.getFilename() || 'trace-download';
        const safeFilename = path.basename(rawFilename);
        const autoSaveDir = getAutoSaveDirForTest();

        if (autoSaveDir) {
            item.setSavePath(path.join(autoSaveDir, safeFilename));
        } else {
            const downloadsDir = app.getPath('downloads');
            item.setSaveDialogOptions({
                title: 'Simpan Berkas — TRACE Agentic',
                defaultPath: path.join(downloadsDir, safeFilename),
                filters: buildFileFilters(safeFilename),
            });
        }

        const downloadId = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
        activeDownloads.set(downloadId, {
            filename: safeFilename,
            received: 0,
            total: item.getTotalBytes(),
        });
        updateProgressBar();

        item.on('updated', (_updateEvent, state) => {
            if (state === 'progressing') {
                activeDownloads.set(downloadId, {
                    filename: safeFilename,
                    received: item.getReceivedBytes(),
                    total: item.getTotalBytes(),
                });
                updateProgressBar();
            }
        });

        item.once('done', (_doneEvent, state) => {
            activeDownloads.delete(downloadId);
            updateProgressBar();

            const savedPath = item.getSavePath() || '';
            onDownloadEvent({
                filename: safeFilename,
                state,
                savedPath,
            });

            if (state === 'completed') {
                showDownloadNotification(
                    'Unduhan selesai',
                    `${safeFilename} berhasil disimpan.`,
                    savedPath
                );
            } else if (state !== 'cancelled') {
                showDownloadNotification(
                    'Unduhan gagal',
                    `Gagal mengunduh ${safeFilename}.`
                );
            }
        });
    });
}

module.exports = {
    setupDownloadHandling,
    buildFileFilters,
};
