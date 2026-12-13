/**
 * Map Chromium/Electron `did-fail-load` and certificate error codes into concise
 * Indonesian explanations for the local offline/error screen.
 */

const CONNECTION_ERROR_MAP = {
    [-2]: {
        title: 'Koneksi gagal',
        reason: 'Permintaan ke server gagal diproses oleh jaringan.',
    },
    [-3]: null, // ERR_ABORTED (canceled navigation / redirect) - ignore
    [-6]: {
        title: 'Berkas tidak ditemukan',
        reason: 'Sumber daya yang diminta tidak tersedia.',
    },
    [-7]: {
        title: 'Waktu koneksi habis',
        reason: 'Server tidak merespons dalam batas waktu yang wajar (timeout).',
    },
    [-21]: {
        title: 'Jaringan berubah',
        reason: 'Koneksi jaringan terputus atau berpindah saat memuat halaman.',
    },
    [-100]: {
        title: 'Koneksi ditutup server',
        reason: 'Server menutup koneksi secara tiba-tiba sebelum halaman selesai dimuat.',
    },
    [-101]: {
        title: 'Koneksi direset',
        reason: 'Koneksi jaringan direset oleh server atau perangkat jaringan.',
    },
    [-102]: {
        title: 'Koneksi ditolak',
        reason: 'Server menolak koneksi. Pastikan server TRACE Agentic sedang berjalan dan port sesuai.',
    },
    [-105]: {
        title: 'Nama server tidak ditemukan (DNS gagal)',
        reason: 'Alamat domain server tidak dapat diselesaikan oleh DNS. Periksa koneksi internet atau alamat server.',
    },
    [-106]: {
        title: 'Tidak ada koneksi internet',
        reason: 'Perangkat Anda sedang offline atau tidak terhubung ke jaringan.',
    },
    [-109]: {
        title: 'Alamat server tidak terjangkau',
        reason: 'Server tujuan tidak dapat dijangkau dari jaringan saat ini.',
    },
    [-118]: {
        title: 'Waktu tunggu koneksi habis',
        reason: 'Server terlalu lama merespons permintaan koneksi.',
    },
    [-137]: {
        title: 'Resolusi nama server gagal',
        reason: 'DNS gagal menerjemahkan alamat server.',
    },
    [-200]: {
        title: 'Sertifikat TLS tidak cocok',
        reason: 'Sertifikat keamanan server tidak sesuai dengan nama domain pada alamat server.',
    },
    [-201]: {
        title: 'Sertifikat TLS kedaluwarsa atau belum berlaku',
        reason: 'Masa berlaku sertifikat HTTPS server sudah habis atau jam sistem belum sinkron.',
    },
    [-202]: {
        title: 'Sertifikat TLS tidak tepercaya',
        reason: 'Sertifikat HTTPS server ditandatangani oleh otoritas yang tidak tepercaya (misalnya self-signed).',
    },
    [-207]: {
        title: 'Sertifikat TLS tidak valid',
        reason: 'Sertifikat keamanan server ditolak karena tidak valid.',
    },
    [-501]: {
        title: 'Respons server tidak aman',
        reason: 'Terjadi kegagalan verifikasi keamanan TLS saat menghubungi server.',
    },
};

/**
 * Return structured Indonesian error info for a `did-fail-load` event,
 * or `null` when the error should be ignored (such as ERR_ABORTED -3).
 *
 * @param {number} errorCode
 * @param {string} [errorDescription]
 * @param {string} [validatedUrl]
 * @returns {{ code: number, description: string, url: string, title: string, reason: string } | null}
 */
function classifyLoadError(errorCode, errorDescription = '', validatedUrl = '') {
    if (errorCode === -3) {
        return null;
    }

    if (errorCode <= -200 && errorCode >= -299) {
        const specific = CONNECTION_ERROR_MAP[errorCode];
        return {
            code: errorCode,
            description: errorDescription || 'ERR_CERT_INVALID',
            url: validatedUrl,
            title: specific ? specific.title : 'Masalah sertifikat HTTPS',
            reason: specific
                ? specific.reason
                : 'Sertifikat TLS/HTTPS server bermasalah sehingga koneksi aman ditolak.',
        };
    }

    const mapped = CONNECTION_ERROR_MAP[errorCode];
    if (mapped) {
        return {
            code: errorCode,
            description: errorDescription || '',
            url: validatedUrl,
            title: mapped.title,
            reason: mapped.reason,
        };
    }

    return {
        code: errorCode,
        description: errorDescription || 'ERR_CONNECTION_FAILED',
        url: validatedUrl,
        title: 'Server tidak dapat dihubungi',
        reason: `Gagal memuat server (${errorDescription || `kode ${errorCode}`}). Periksa apakah server sedang berjalan dan dapat diakses.`,
    };
}

module.exports = {
    classifyLoadError,
};
