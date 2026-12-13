const GITHUB_ORIGIN = 'https://github.com';

const GITHUB_OAUTH_PATH_PREFIXES = [
    '/login',
    '/session',
    '/sessions/',
    '/account_verifications/',
    '/u2f/',
    '/two_factor/',
    '/auth/',
    '/settings/two_factor',
];

/**
 * Safely parse a URL string. Returns null for invalid inputs.
 *
 * @param {string} rawUrl
 * @returns {URL | null}
 */
function safeParseUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || !rawUrl.trim()) {
        return null;
    }
    try {
        return new URL(rawUrl);
    } catch {
        return null;
    }
}

/**
 * Check if a URL has an http or https protocol.
 *
 * @param {URL | null} parsedUrl
 * @returns {boolean}
 */
function isHttpOrHttps(parsedUrl) {
    return Boolean(parsedUrl && (parsedUrl.protocol === 'http:' || parsedUrl.protocol === 'https:'));
}

/**
 * Check if a parsed URL belongs to GitHub's OAuth / login / 2FA flow.
 * Excludes arbitrary repository pages and GitHub App installation URLs.
 *
 * @param {URL | null} parsedUrl
 * @returns {boolean}
 */
function isGitHubOAuthPath(parsedUrl) {
    if (!parsedUrl || parsedUrl.origin !== GITHUB_ORIGIN) {
        return false;
    }
    const path = parsedUrl.pathname;
    if (path === '/login/oauth/authorize') {
        return true;
    }
    return GITHUB_OAUTH_PATH_PREFIXES.some((prefix) => {
        if (prefix.endsWith('/')) {
            return path.startsWith(prefix);
        }
        return path === prefix || path.startsWith(`${prefix}/`);
    });
}

/**
 * Check if a parsed URL is specifically the GitHub OAuth authorize entrypoint.
 *
 * @param {URL | null} parsedUrl
 * @returns {boolean}
 */
function isGitHubOAuthAuthorizeUrl(parsedUrl) {
    return Boolean(
        parsedUrl &&
        parsedUrl.origin === GITHUB_ORIGIN &&
        parsedUrl.pathname === '/login/oauth/authorize'
    );
}

/**
 * Decide how a top-level navigation or server redirect should be handled.
 *
 * @param {object} params
 * @param {string} params.targetUrl
 * @param {string} params.serverOrigin
 * @param {boolean} params.githubOAuthActive
 * @param {boolean} params.isRedirect
 * @param {string | null} [params.currentUrl]
 * @returns {{ decision: 'allow' | 'external' | 'deny', nextGithubOAuthActive: boolean, reason: string }}
 */
function evaluateNavigation({ targetUrl, serverOrigin, githubOAuthActive, isRedirect, currentUrl = null }) {
    const parsedTarget = safeParseUrl(targetUrl);
    if (!parsedTarget || !isHttpOrHttps(parsedTarget)) {
        return {
            decision: 'deny',
            nextGithubOAuthActive: githubOAuthActive,
            reason: 'disallowed-scheme',
        };
    }

    const parsedServerOrigin = safeParseUrl(serverOrigin)?.origin || null;
    if (!parsedServerOrigin) {
        return {
            decision: 'deny',
            nextGithubOAuthActive: false,
            reason: 'invalid-server-origin',
        };
    }

    if (parsedTarget.origin === parsedServerOrigin) {
        // Returning to callback or any server page completes/clears the OAuth external hop.
        const isConnectEndpoint = parsedTarget.pathname === '/settings/github/connect';
        return {
            decision: 'allow',
            nextGithubOAuthActive: isConnectEndpoint ? githubOAuthActive : false,
            reason: 'same-origin',
        };
    }

    // Starting OAuth: server /settings/github/connect redirects to github.com/login/oauth/authorize
    const parsedCurrent = safeParseUrl(currentUrl);
    const comingFromServer = parsedCurrent && parsedCurrent.origin === parsedServerOrigin;

    if (isRedirect && comingFromServer && isGitHubOAuthAuthorizeUrl(parsedTarget)) {
        return {
            decision: 'allow',
            nextGithubOAuthActive: true,
            reason: 'github-oauth-start',
        };
    }

    if (githubOAuthActive && isGitHubOAuthPath(parsedTarget)) {
        return {
            decision: 'allow',
            nextGithubOAuthActive: true,
            reason: 'github-oauth-step',
        };
    }

    return {
        decision: isRedirect ? 'deny' : 'external',
        nextGithubOAuthActive: githubOAuthActive,
        reason: isRedirect ? 'unexpected-external-redirect' : 'external-link',
    };
}

/**
 * Decide how a popup (`target="_blank"` / `window.open`) should be handled.
 *
 * @param {object} params
 * @param {string} params.targetUrl
 * @param {string} params.serverOrigin
 * @returns {{ decision: 'in-app-child' | 'external' | 'deny', reason: string }}
 */
function evaluateWindowOpen({ targetUrl, serverOrigin }) {
    const parsedTarget = safeParseUrl(targetUrl);
    if (!parsedTarget || !isHttpOrHttps(parsedTarget)) {
        return { decision: 'deny', reason: 'disallowed-scheme' };
    }

    const parsedServerOrigin = safeParseUrl(serverOrigin)?.origin || null;
    if (!parsedServerOrigin) {
        return { decision: 'deny', reason: 'invalid-server-origin' };
    }

    if (parsedTarget.origin === parsedServerOrigin) {
        return { decision: 'in-app-child', reason: 'same-origin-popup' };
    }

    return { decision: 'external', reason: 'external-popup' };
}

/**
 * Permission handler policy: allow ONLY clipboard write (`clipboard-sanitized-write`)
 * from the configured server origin. Deny camera, microphone, geolocation, etc.
 *
 * @param {object} params
 * @param {string} params.permission
 * @param {string} params.requestingUrl
 * @param {string} params.serverOrigin
 * @returns {boolean}
 */
function isPermissionAllowed({ permission, requestingUrl, serverOrigin }) {
    if (permission !== 'clipboard-sanitized-write') {
        return false;
    }

    const parsedRequesting = safeParseUrl(requestingUrl);
    const parsedServer = safeParseUrl(serverOrigin);
    if (!parsedRequesting || !parsedServer) {
        return false;
    }

    return parsedRequesting.origin === parsedServer.origin;
}

module.exports = {
    GITHUB_ORIGIN,
    safeParseUrl,
    isHttpOrHttps,
    isGitHubOAuthPath,
    isGitHubOAuthAuthorizeUrl,
    evaluateNavigation,
    evaluateWindowOpen,
    isPermissionAllowed,
};
