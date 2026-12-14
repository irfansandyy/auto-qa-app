(async function initAboutPage() {
    const updateStatusEl = document.getElementById('update-status');
    const checkUpdatesBtn = document.getElementById('btn-check-updates');

    function renderUpdateStatus(status) {
        if (!status) {
            updateStatusEl.textContent = 'Status pembaruan tidak tersedia.';
            return;
        }
        updateStatusEl.textContent = status.message || status.state || '-';
    }

    function setCheckingButton(disabled) {
        checkUpdatesBtn.disabled = disabled;
        checkUpdatesBtn.textContent = disabled ? 'Memeriksa...' : 'Cek Pembaruan';
    }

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

    try {
        const status = await window.traceDesktop.getUpdateStatus();
        renderUpdateStatus(status);
        if (status && (status.state === 'disabled' || status.state === 'downloading' || status.state === 'downloaded')) {
            checkUpdatesBtn.disabled = status.state === 'disabled';
            if (status.state === 'downloading') {
                checkUpdatesBtn.textContent = 'Mengunduh...';
            }
        }
    } catch {
        renderUpdateStatus(null);
    }

    window.traceDesktop.onUpdateStatus((status) => {
        renderUpdateStatus(status);
        if (status.state === 'checking') {
            setCheckingButton(true);
        } else if (status.state === 'downloading') {
            checkUpdatesBtn.disabled = true;
            checkUpdatesBtn.textContent = 'Mengunduh...';
        } else if (status.state === 'disabled') {
            checkUpdatesBtn.disabled = true;
            checkUpdatesBtn.textContent = 'Cek Pembaruan';
        } else {
            setCheckingButton(false);
        }
    });

    checkUpdatesBtn.addEventListener('click', async () => {
        setCheckingButton(true);
        try {
            const status = await window.traceDesktop.checkForUpdates();
            renderUpdateStatus(status);
            if (status && status.state === 'downloading') {
                checkUpdatesBtn.disabled = true;
                checkUpdatesBtn.textContent = 'Mengunduh...';
                return;
            }
        } catch {
            updateStatusEl.textContent = 'Gagal memeriksa pembaruan.';
        }
        setCheckingButton(false);
    });

    document.getElementById('btn-close').addEventListener('click', () => {
        window.traceDesktop.closeWindow();
    });
})();
