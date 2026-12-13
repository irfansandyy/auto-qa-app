const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('traceDesktop', {
    retryLoad: () => ipcRenderer.invoke('trace:retry-load'),
    closeWindow: () => ipcRenderer.invoke('trace:close-window'),
    getErrorState: () => ipcRenderer.invoke('trace:get-error-state'),
    getAppInfo: () => ipcRenderer.invoke('trace:get-app-info'),
});
