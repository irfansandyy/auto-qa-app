const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('traceDesktop', {
    retryLoad: () => ipcRenderer.invoke('trace:retry-load'),
    closeWindow: () => ipcRenderer.invoke('trace:close-window'),
    getErrorState: () => ipcRenderer.invoke('trace:get-error-state'),
    getAppInfo: () => ipcRenderer.invoke('trace:get-app-info'),
    getUpdateStatus: () => ipcRenderer.invoke('trace:get-update-status'),
    checkForUpdates: () => ipcRenderer.invoke('trace:check-for-updates'),
    onUpdateStatus: (callback) => {
        if (typeof callback !== 'function') {
            return;
        }
        ipcRenderer.on('trace:update-status', (_event, status) => callback(status));
    },
});
