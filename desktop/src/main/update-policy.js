const UPDATE_STARTUP_DELAY_MS = 6000;
const UPDATE_CHECK_INTERVAL_MS = 4 * 60 * 60 * 1000;
const UPDATE_BUSY_STATES = new Set(['checking', 'downloading']);
const MAX_ERROR_LENGTH = 160;

/**
 * Auto-update is only supported for installed Windows builds (NSIS).
 * Unpackaged development builds and portable builds cannot self-update.
 *
 * @param {object} params
 * @param {boolean} params.isPackaged
 * @param {string} params.platform
 * @returns {boolean}
 */
function isUpdaterEnabled({ isPackaged, platform }) {
    return Boolean(isPackaged) && platform === 'win32';
}

/**
 * @param {object} params
 * @param {boolean} params.isPackaged
 * @param {string} params.platform
 * @param {string} params.currentVersion
 * @returns {{ state: string, version: string | null, percent: number | null, message: string }}
 */
function initialUpdateStatus({ isPackaged, platform, currentVersion }) {
    if (!isUpdaterEnabled({ isPackaged, platform })) {
        return {
            state: 'disabled',
            version: currentVersion || null,
            percent: null,
            message: 'Pembaruan otomatis hanya tersedia pada aplikasi Windows yang sudah dipasang.',
        };
    }

    return {
        state: 'idle',
        version: currentVersion || null,
        percent: null,
        message: currentVersion
            ? `Versi ${currentVersion} terpasang.`
            : 'Pembaruan otomatis siap.',
    };
}

/**
 * @param {string} state
 * @returns {boolean}
 */
function isBusyState(state) {
    return UPDATE_BUSY_STATES.has(state);
}

/**
 * Clamp a download progress percentage into a whole number between 0 and 100.
 *
 * @param {unknown} percent
 * @returns {number}
 */
function normalizeProgressPercent(percent) {
    const value = Number(percent);
    if (!Number.isFinite(value)) {
        return 0;
    }
    return Math.max(0, Math.min(100, Math.round(value)));
}

/**
 * Shorten and de-noise updater error messages before showing them to users.
 *
 * @param {unknown} error
 * @returns {string}
 */
function describeUpdateError(error) {
    const raw = typeof error === 'string'
        ? error
        : (error && typeof error.message === 'string' ? error.message : '');
    const compact = raw.replace(/\s+/g, ' ').trim();

    if (!compact) {
        return 'Terjadi kesalahan saat memeriksa pembaruan.';
    }

    if (/ENOTFOUND|ETIMEDOUT|ECONNREFUSED|ECONNRESET|EAI_AGAIN|net::ERR_/i.test(compact)) {
        return 'Tidak dapat terhubung ke server pembaruan. Periksa koneksi internet Anda.';
    }

    if (/404|latest\.yml|Cannot find channel/i.test(compact)) {
        return 'Informasi pembaruan belum tersedia di server rilis.';
    }

    const trimmed = compact.length > MAX_ERROR_LENGTH
        ? `${compact.slice(0, MAX_ERROR_LENGTH - 1)}…`
        : compact;
    return trimmed;
}

/**
 * Build the Indonesian status object for a manual or automatic update check.
 *
 * @param {object} params
 * @param {string} params.state
 * @param {string | null} [params.currentVersion]
 * @param {string | null} [params.version]
 * @param {number | null} [params.percent]
 * @param {unknown} [params.error]
 * @returns {{ state: string, version: string | null, percent: number | null, message: string }}
 */
function buildStatus({ state, currentVersion = null, version = null, percent = null, error = null }) {
    const base = {
        state,
        version: version || currentVersion || null,
        percent: null,
        message: '',
    };

    switch (state) {
        case 'idle':
            base.message = currentVersion
                ? `Versi ${currentVersion} terpasang.`
                : 'Pembaruan otomatis siap.';
            return base;
        case 'checking':
            base.message = 'Memeriksa pembaruan...';
            return base;
        case 'downloading': {
            const clamped = normalizeProgressPercent(percent);
            base.percent = clamped;
            base.message = version
                ? `Mengunduh pembaruan versi ${version} (${clamped}%)...`
                : `Mengunduh pembaruan (${clamped}%)...`;
            return base;
        }
        case 'downloaded':
            base.percent = 100;
            base.message = `Pembaruan versi ${version || 'terbaru'} siap dipasang. Mulai ulang aplikasi untuk memperbarui.`;
            return base;
        case 'up-to-date':
            base.message = currentVersion
                ? `Aplikasi sudah menggunakan versi terbaru (${currentVersion}).`
                : 'Aplikasi sudah menggunakan versi terbaru.';
            return base;
        case 'error':
            base.message = `Gagal memeriksa pembaruan: ${describeUpdateError(error)}`;
            return base;
        case 'disabled':
            base.message = 'Pembaruan otomatis hanya tersedia pada aplikasi Windows yang sudah dipasang.';
            return base;
        default:
            base.state = 'idle';
            base.message = 'Status pembaruan tidak diketahui.';
            return base;
    }
}

/**
 * Dialog options shown once an update has been downloaded.
 *
 * @param {string | null} version
 * @returns {object}
 */
function buildRestartPrompt(version) {
    return {
        type: 'info',
        buttons: ['Restart sekarang', 'Nanti'],
        defaultId: 0,
        cancelId: 1,
        title: 'Pembaruan tersedia',
        message: version
            ? `Versi ${version} telah diunduh.`
            : 'Pembaruan aplikasi telah diunduh.',
        detail: 'Mulai ulang aplikasi untuk memasang pembaruan. Jika memilih Nanti, pembaruan dipasang saat aplikasi ditutup.',
    };
}

module.exports = {
    UPDATE_STARTUP_DELAY_MS,
    UPDATE_CHECK_INTERVAL_MS,
    isUpdaterEnabled,
    initialUpdateStatus,
    isBusyState,
    normalizeProgressPercent,
    describeUpdateError,
    buildStatus,
    buildRestartPrompt,
};
