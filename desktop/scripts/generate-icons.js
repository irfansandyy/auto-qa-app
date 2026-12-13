const fs = require('node:fs');
const path = require('node:path');
const { app, BrowserWindow } = require('electron');

const DESKTOP_ROOT = path.resolve(__dirname, '..');
const ASSETS_DIR = path.join(DESKTOP_ROOT, 'assets');
const BUILD_DIR = path.join(DESKTOP_ROOT, 'build');
const FAVICON_SVG = path.join(ASSETS_DIR, 'favicon.svg');

/**
 * Build a Windows multi-resolution .ico file containing PNG payloads.
 * Supported since Windows Vista and accepted by electron-builder / NSIS.
 *
 * @param {Array<{ size: number, png: Buffer }>} entries
 * @returns {Buffer}
 */
function buildIcoFromPngs(entries) {
    const header = Buffer.alloc(6);
    header.writeUInt16LE(0, 0); // reserved
    header.writeUInt16LE(1, 2); // type: 1 = icon
    header.writeUInt16LE(entries.length, 4);

    const directory = Buffer.alloc(16 * entries.length);
    let offset = 6 + directory.length;

    entries.forEach((entry, index) => {
        const dirOffset = index * 16;
        const dim = entry.size >= 256 ? 0 : entry.size;
        directory.writeUInt8(dim, dirOffset + 0); // width
        directory.writeUInt8(dim, dirOffset + 1); // height
        directory.writeUInt8(0, dirOffset + 2); // color palette
        directory.writeUInt8(0, dirOffset + 3); // reserved
        directory.writeUInt16LE(1, dirOffset + 4); // color planes
        directory.writeUInt16LE(32, dirOffset + 6); // bits per pixel
        directory.writeUInt32LE(entry.png.length, dirOffset + 8);
        directory.writeUInt32LE(offset, dirOffset + 12);
        offset += entry.png.length;
    });

    return Buffer.concat([header, directory, ...entries.map((entry) => entry.png)]);
}

function buildIconHtml(svgContent) {
    // Strip outer <svg ...> and </svg> to embed inside a branded #141F30 rounded badge.
    const inner = svgContent
        .replace(/^[\s\S]*?<svg[^>]*>/i, '')
        .replace(/<\/svg>[\s\S]*$/i, '')
        .replace(/<style>[\s\S]*?<\/style>/i, '');

    return `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  html, body {
    margin: 0;
    padding: 0;
    width: 512px;
    height: 512px;
    background: transparent;
    overflow: hidden;
  }
  svg.badge {
    display: block;
    width: 512px;
    height: 512px;
  }
  .ink { fill: #F5F5F0; }
  .line { stroke: #F5F5F0; }
  .check { stroke: #76A7FF; }
</style>
</head>
<body>
  <svg class="badge" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
    <defs>
      <linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">
        <stop offset="0%" stop-color="#19283E"/>
        <stop offset="100%" stop-color="#101A29"/>
      </linearGradient>
    </defs>
    <rect x="16" y="16" width="480" height="480" rx="108" fill="url(#bg)" stroke="#2A3E5C" stroke-width="6"/>
    <g transform="translate(86, 86) scale(10.625)">
      ${inner}
    </g>
  </svg>
</body>
</html>`;
}

app.commandLine.appendSwitch('force-device-scale-factor', '1');

app.whenReady().then(async () => {
    fs.mkdirSync(BUILD_DIR, { recursive: true });
    fs.mkdirSync(ASSETS_DIR, { recursive: true });

    const svgContent = fs.readFileSync(FAVICON_SVG, 'utf8');
    const html = buildIconHtml(svgContent);

    const win = new BrowserWindow({
        width: 512,
        height: 512,
        useContentSize: true,
        show: false,
        frame: false,
        transparent: true,
        webPreferences: {
            sandbox: true,
            contextIsolation: true,
            nodeIntegration: false,
        },
    });

    await win.loadURL(`data:text/html;charset=utf-8,${encodeURIComponent(html)}`);
    const baseImage = await win.webContents.capturePage();

    const png512 = baseImage.resize({ width: 512, height: 512, quality: 'best' }).toPNG();
    const png256 = baseImage.resize({ width: 256, height: 256, quality: 'best' }).toPNG();

    fs.writeFileSync(path.join(BUILD_DIR, 'icon.png'), png512);
    fs.writeFileSync(path.join(ASSETS_DIR, 'icon.png'), png256);

    const icoSizes = [16, 24, 32, 48, 64, 128, 256];
    const icoEntries = icoSizes.map((size) => ({
        size,
        png: baseImage.resize({ width: size, height: size, quality: 'best' }).toPNG(),
    }));
    fs.writeFileSync(path.join(BUILD_DIR, 'icon.ico'), buildIcoFromPngs(icoEntries));

    win.destroy();
    console.log('Generated build/icon.png, build/icon.ico, and assets/icon.png');
    app.exit(0);
}).catch((error) => {
    console.error(error);
    app.exit(1);
});
