const fs = require('node:fs');
const path = require('node:path');

const DEFAULT_WINDOW_BOUNDS = {
    width: 1280,
    height: 820,
    isMaximized: false,
};

/**
 * Persists only window size and position in `userData/trace-window-state.json`.
 * Never reads or writes server addresses (`trace-desktop-config.json` is ignored).
 */
class WindowStateStore {
    /**
     * @param {string} userDataDir
     */
    constructor(userDataDir) {
        this.filePath = path.join(userDataDir, 'trace-window-state.json');
        this.bounds = this.#load();
    }

    #load() {
        try {
            if (!fs.existsSync(this.filePath)) {
                return { ...DEFAULT_WINDOW_BOUNDS };
            }
            const raw = fs.readFileSync(this.filePath, 'utf8');
            const parsed = JSON.parse(raw);
            return this.#sanitizeBounds(parsed);
        } catch {
            return { ...DEFAULT_WINDOW_BOUNDS };
        }
    }

    #sanitizeBounds(bounds) {
        if (!bounds || typeof bounds !== 'object') {
            return { ...DEFAULT_WINDOW_BOUNDS };
        }
        const width = Number.isFinite(bounds.width) ? Math.max(900, Math.round(bounds.width)) : DEFAULT_WINDOW_BOUNDS.width;
        const height = Number.isFinite(bounds.height) ? Math.max(620, Math.round(bounds.height)) : DEFAULT_WINDOW_BOUNDS.height;
        const x = Number.isFinite(bounds.x) ? Math.round(bounds.x) : undefined;
        const y = Number.isFinite(bounds.y) ? Math.round(bounds.y) : undefined;
        const isMaximized = Boolean(bounds.isMaximized);

        const sanitized = { width, height, isMaximized };
        if (x !== undefined && y !== undefined) {
            sanitized.x = x;
            sanitized.y = y;
        }
        return sanitized;
    }

    getWindowBounds() {
        return { ...this.bounds };
    }

    setWindowBounds(bounds) {
        this.bounds = this.#sanitizeBounds(bounds);
        try {
            fs.mkdirSync(path.dirname(this.filePath), { recursive: true });
            const tmpPath = `${this.filePath}.tmp`;
            fs.writeFileSync(tmpPath, JSON.stringify(this.bounds, null, 2), 'utf8');
            fs.renameSync(tmpPath, this.filePath);
        } catch {
            // Ignore transient disk write failures when saving window bounds.
        }
    }
}

module.exports = {
    WindowStateStore,
    DEFAULT_WINDOW_BOUNDS,
};
