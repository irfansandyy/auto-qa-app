const { Menu, app, clipboard, shell } = require('electron');
const { isHttpOrHttps, safeParseUrl } = require('./navigation-policy');

/**
 * Build and install the application menu with Indonesian labels and standard shortcuts.
 *
 * @param {object} handlers
 */
function buildApplicationMenu(handlers) {
    const isMac = process.platform === 'darwin';

    const template = [
        ...(isMac
            ? [{
                label: app.name,
                submenu: [
                    { label: 'Tentang TRACE Agentic', click: handlers.openAbout },
                    { type: 'separator' },
                    { role: 'hide', label: 'Sembunyikan' },
                    { role: 'hideOthers', label: 'Sembunyikan lainnya' },
                    { role: 'unhide', label: 'Tampilkan semua' },
                    { type: 'separator' },
                    { role: 'quit', label: 'Keluar' },
                ],
            }]
            : []),
        {
            label: 'Aplikasi',
            submenu: [
                { label: 'Beranda', accelerator: 'Alt+Home', click: handlers.goHome },
                { label: 'Hapus data sesi...', click: handlers.clearSessionData },
                { type: 'separator' },
                ...(!isMac ? [{ label: 'Tentang', click: handlers.openAbout }, { type: 'separator' }] : []),
                { role: 'quit', label: isMac ? 'Tutup Jendela' : 'Keluar', accelerator: isMac ? 'Cmd+W' : 'Alt+F4' },
            ],
        },
        {
            label: 'Sunting',
            submenu: [
                { role: 'undo', label: 'Urungkan' },
                { role: 'redo', label: 'Ulangi' },
                { type: 'separator' },
                { role: 'cut', label: 'Potong' },
                { role: 'copy', label: 'Salin' },
                { role: 'paste', label: 'Tempel' },
                { role: 'selectAll', label: 'Pilih semua' },
            ],
        },
        {
            label: 'Navigasi',
            submenu: [
                { label: 'Kembali', accelerator: 'Alt+Left', click: handlers.goBack },
                { label: 'Maju', accelerator: 'Alt+Right', click: handlers.goForward },
                { label: 'Muat ulang', accelerator: 'CmdOrCtrl+R', click: handlers.reload },
                { label: 'Muat ulang (F5)', accelerator: 'F5', visible: false, click: handlers.reload },
                { type: 'separator' },
                { label: 'Beranda', click: handlers.goHome },
            ],
        },
        {
            label: 'Tampilan',
            submenu: [
                { label: 'Perbesar (Zoom in)', accelerator: 'CmdOrCtrl+=', click: handlers.zoomIn },
                { label: 'Perkecil (Zoom out)', accelerator: 'CmdOrCtrl+-', click: handlers.zoomOut },
                { label: 'Ukuran normal (Reset zoom)', accelerator: 'CmdOrCtrl+0', click: handlers.zoomReset },
                { type: 'separator' },
                { role: 'togglefullscreen', label: 'Layar penuh', accelerator: 'F11' },
                ...(!app.isPackaged
                    ? [
                        { type: 'separator' },
                        { role: 'toggleDevTools', label: 'Alat Pengembang (Dev)' },
                    ]
                    : []),
            ],
        },
        {
            label: 'Bantuan',
            submenu: [
                { label: 'Tentang TRACE Agentic', click: handlers.openAbout },
            ],
        },
    ];

    const menu = Menu.buildFromTemplate(template);
    Menu.setApplicationMenu(menu);
    return menu;
}

/**
 * Attach a localized right-click context menu to a BrowserWindow's webContents.
 *
 * @param {Electron.WebContents} webContents
 */
function attachContextMenu(webContents) {
    webContents.on('context-menu', (_event, params) => {
        const items = [];

        if (params.isEditable) {
            items.push(
                { role: 'undo', label: 'Urungkan', enabled: params.editFlags.canUndo },
                { role: 'redo', label: 'Ulangi', enabled: params.editFlags.canRedo },
                { type: 'separator' },
                { role: 'cut', label: 'Potong', enabled: params.editFlags.canCut },
                { role: 'copy', label: 'Salin', enabled: params.editFlags.canCopy },
                { role: 'paste', label: 'Tempel', enabled: params.editFlags.canPaste },
                { role: 'selectAll', label: 'Pilih semua', enabled: params.editFlags.canSelectAll },
            );
        } else if (params.selectionText && params.selectionText.trim().length > 0) {
            items.push(
                { role: 'copy', label: 'Salin' },
                { role: 'selectAll', label: 'Pilih semua' },
            );
        }

        const parsedLink = safeParseUrl(params.linkURL);
        if (parsedLink && isHttpOrHttps(parsedLink)) {
            if (items.length > 0) {
                items.push({ type: 'separator' });
            }
            items.push({
                label: 'Salin alamat tautan',
                click: () => clipboard.writeText(parsedLink.toString()),
            });
            items.push({
                label: 'Buka tautan di browser',
                click: () => shell.openExternal(parsedLink.toString()),
            });
        }

        if (params.hasImageContents) {
            const parsedImage = safeParseUrl(params.srcURL);
            if (parsedImage && isHttpOrHttps(parsedImage)) {
                if (items.length > 0) {
                    items.push({ type: 'separator' });
                }
                items.push({
                    label: 'Simpan gambar...',
                    click: () => webContents.downloadURL(parsedImage.toString()),
                });
            }
        }

        if (items.length === 0) {
            items.push(
                {
                    label: 'Kembali',
                    enabled: webContents.navigationHistory.canGoBack(),
                    click: () => webContents.navigationHistory.goBack(),
                },
                {
                    label: 'Maju',
                    enabled: webContents.navigationHistory.canGoForward(),
                    click: () => webContents.navigationHistory.goForward(),
                },
                {
                    label: 'Muat ulang',
                    click: () => webContents.reload(),
                },
            );
        }

        const menu = Menu.buildFromTemplate(items);
        menu.popup({ window: undefined });
    });
}

module.exports = {
    buildApplicationMenu,
    attachContextMenu,
};
