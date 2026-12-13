(async function initAboutPage() {
    try {
        const info = await window.traceDesktop.getAppInfo();
        document.getElementById('app-version').textContent = info.appVersion || '-';
        document.getElementById('server-url').textContent = info.serverUrl || '-';
        document.getElementById('electron-version').textContent = info.electronVersion || '-';
        document.getElementById('chrome-version').textContent = info.chromeVersion || '-';
        document.getElementById('node-version').textContent = info.nodeVersion || '-';
    } catch {
        // Ignore
    }

    document.getElementById('btn-close').addEventListener('click', () => {
        window.traceDesktop.closeWindow();
    });
})();
