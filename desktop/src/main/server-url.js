const PRODUCTION_SERVER_URL = 'https://trace-agentic.southeastasia.cloudapp.azure.com';
const ENV_SERVER_URL_VAR = 'TRACE_SERVER_URL';

const LOOPBACK_HOSTS = new Set(['localhost', '127.0.0.1']);

/**
 * Validate and normalize a TRACE Agentic server URL.
 * Accepts only `https://` for remote hosts and `http://` exclusively for
 * `localhost` or `127.0.0.1`. Rejects credentials, query strings, and hashes.
 *
 * @param {string} rawInput
 * @returns {{ ok: true, url: string, origin: string } | { ok: false, errorCode: string, message: string }}
 */
function validateServerUrl(rawInput) {
    if (typeof rawInput !== 'string') {
        return {
            ok: false,
            errorCode: 'EMPTY_URL',
            message: 'Alamat server tidak boleh kosong.',
        };
    }

    const trimmed = rawInput.trim();
    if (!trimmed) {
        return {
            ok: false,
            errorCode: 'EMPTY_URL',
            message: 'Alamat server tidak boleh kosong.',
        };
    }

    let parsed;
    try {
        parsed = new URL(trimmed);
    } catch {
        return {
            ok: false,
            errorCode: 'INVALID_URL',
            message: 'Format alamat server tidak valid. Gunakan URL lengkap seperti https://contoh.com atau http://127.0.0.1:8000.',
        };
    }

    if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
        return {
            ok: false,
            errorCode: 'INVALID_PROTOCOL',
            message: 'Skema URL tidak didukung. Gunakan https:// (atau http:// khusus localhost dan 127.0.0.1).',
        };
    }

    if (!parsed.hostname) {
        return {
            ok: false,
            errorCode: 'INVALID_HOST',
            message: 'Nama host server tidak valid.',
        };
    }

    if (parsed.username || parsed.password) {
        return {
            ok: false,
            errorCode: 'CREDENTIALS_NOT_ALLOWED',
            message: 'Alamat server tidak boleh mengandung username atau kata sandi di URL.',
        };
    }

    if (parsed.search || parsed.hash) {
        return {
            ok: false,
            errorCode: 'QUERY_OR_HASH_NOT_ALLOWED',
            message: 'Alamat server tidak boleh mengandung query string atau fragment (#).',
        };
    }

    const hostname = parsed.hostname.toLowerCase();
    if (parsed.protocol === 'http:' && !LOOPBACK_HOSTS.has(hostname)) {
        return {
            ok: false,
            errorCode: 'HTTP_NOT_ALLOWED',
            message: 'Koneksi HTTP tanpa enkripsi hanya diizinkan untuk localhost dan 127.0.0.1. Gunakan https:// untuk alamat lain.',
        };
    }

    const cleanPath = parsed.pathname.replace(/\/+$/, '');
    const normalized = `${parsed.origin}${cleanPath}`;

    return {
        ok: true,
        url: normalized,
        origin: parsed.origin,
    };
}

/**
 * Resolve the active TRACE Agentic server URL.
 * Packaged production builds are locked to PRODUCTION_SERVER_URL and ignore
 * environment variables. Only unpackaged builds (`isPackaged === false`) may
 * override the address via `TRACE_SERVER_URL`.
 *
 * @param {object} [options]
 * @param {boolean} [options.isPackaged=true]
 * @param {NodeJS.ProcessEnv} [options.env=process.env]
 * @returns {{ url: string, origin: string, source: 'production' | 'env' }}
 */
function resolveServerUrl({ isPackaged = true, env = process.env } = {}) {
    if (!isPackaged) {
        const override = env?.[ENV_SERVER_URL_VAR];
        if (typeof override === 'string' && override.trim() !== '') {
            const validated = validateServerUrl(override);
            if (!validated.ok) {
                throw new Error(`${ENV_SERVER_URL_VAR} tidak valid: ${validated.message}`);
            }
            return {
                url: validated.url,
                origin: validated.origin,
                source: 'env',
            };
        }
    }

    const prod = validateServerUrl(PRODUCTION_SERVER_URL);
    return {
        url: prod.url,
        origin: prod.origin,
        source: 'production',
    };
}

module.exports = {
    PRODUCTION_SERVER_URL,
    ENV_SERVER_URL_VAR,
    LOOPBACK_HOSTS,
    validateServerUrl,
    resolveServerUrl,
};
