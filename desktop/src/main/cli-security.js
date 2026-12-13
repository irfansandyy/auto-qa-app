const VALUE_SWITCHES = new Set([
    '--remote-debugging-port',
    '--remote-allow-origins',
    '--inspect-port',
    '--inspect-publish-uid',
]);

const PREFIX_SWITCHES = [
    '--remote-debugging-port=',
    '--remote-allow-origins=',
    '--inspect=',
    '--inspect-brk=',
    '--inspect-port=',
    '--inspect-publish-uid=',
];

const FLAG_SWITCHES = new Set([
    '--remote-debugging-pipe',
    '--inspect',
    '--inspect-brk',
]);

function isDisallowedSingleArg(arg) {
    const lower = String(arg || '').trim().toLowerCase();
    if (!lower) {
        return false;
    }
    if (FLAG_SWITCHES.has(lower) || VALUE_SWITCHES.has(lower)) {
        return true;
    }
    return PREFIX_SWITCHES.some((prefix) => lower.startsWith(prefix));
}

/**
 * Check whether an argument list contains remote-debugging or Node inspect arguments.
 *
 * @param {string[]} argv
 * @returns {boolean}
 */
function hasDisallowedDebugArgs(argv) {
    if (!Array.isArray(argv)) {
        return false;
    }
    return argv.some((arg) => isDisallowedSingleArg(arg));
}

/**
 * Remove all remote-debugging and Node inspect arguments (including space-separated values).
 *
 * @param {string[]} argv
 * @returns {string[]}
 */
function stripDisallowedDebugArgs(argv) {
    if (!Array.isArray(argv)) {
        return [];
    }
    const clean = [];
    for (let i = 0; i < argv.length; i++) {
        const arg = String(argv[i] ?? '');
        const lower = arg.trim().toLowerCase();

        if (VALUE_SWITCHES.has(lower)) {
            const next = argv[i + 1];
            if (typeof next === 'string' && !next.trim().startsWith('-')) {
                i += 1;
            }
            continue;
        }

        if (isDisallowedSingleArg(arg)) {
            continue;
        }

        clean.push(arg);
    }
    return clean;
}

module.exports = {
    hasDisallowedDebugArgs,
    stripDisallowedDebugArgs,
};
