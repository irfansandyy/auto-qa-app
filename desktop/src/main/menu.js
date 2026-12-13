const { Menu, clipboard, shell } = require('electron');
const { isHttpOrHttps, safeParseUrl } = require('./navigation-policy');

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
    attachContextMenu,
};
