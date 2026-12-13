const test = require('node:test');
const assert = require('node:assert/strict');
const {
    evaluateNavigation,
    evaluateWindowOpen,
    isPermissionAllowed,
} = require('../../src/main/navigation-policy');

const SERVER_ORIGIN = 'https://trace-agentic.southeastasia.cloudapp.azure.com';

test('evaluateNavigation allows exact same-origin URLs and rejects lookalike prefix domains', () => {
    const same = evaluateNavigation({
        targetUrl: `${SERVER_ORIGIN}/dashboard?panel=settings`,
        serverOrigin: SERVER_ORIGIN,
        githubOAuthActive: false,
        isRedirect: false,
    });
    assert.equal(same.decision, 'allow');

    // Lookalike prefix attack: startsWith(SERVER_ORIGIN) would wrongly match!
    const lookalike = evaluateNavigation({
        targetUrl: `${SERVER_ORIGIN}.attacker.example/login`,
        serverOrigin: SERVER_ORIGIN,
        githubOAuthActive: false,
        isRedirect: false,
    });
    assert.equal(lookalike.decision, 'external');

    const lookalikeRedirect = evaluateNavigation({
        targetUrl: `${SERVER_ORIGIN}.attacker.example/login`,
        serverOrigin: SERVER_ORIGIN,
        githubOAuthActive: false,
        isRedirect: true,
        currentUrl: `${SERVER_ORIGIN}/dashboard`,
    });
    assert.equal(lookalikeRedirect.decision, 'deny');
});

test('evaluateNavigation blocks non-http/https schemes', () => {
    for (const bad of ['file:///etc/passwd', 'javascript:alert(1)', 'mailto:user@example.com', 'data:text/html,hi']) {
        const res = evaluateNavigation({
            targetUrl: bad,
            serverOrigin: SERVER_ORIGIN,
            githubOAuthActive: false,
            isRedirect: false,
        });
        assert.equal(res.decision, 'deny', `Expected deny for ${bad}`);
    }
});

test('evaluateNavigation supports full GitHub OAuth flow in same window and clears state on callback', () => {
    // 1. Server redirects /settings/github/connect -> github.com/login/oauth/authorize
    const start = evaluateNavigation({
        targetUrl: 'https://github.com/login/oauth/authorize?client_id=abc&state=xyz',
        serverOrigin: SERVER_ORIGIN,
        githubOAuthActive: false,
        isRedirect: true,
        currentUrl: `${SERVER_ORIGIN}/dashboard?panel=settings`,
    });
    assert.equal(start.decision, 'allow');
    assert.equal(start.nextGithubOAuthActive, true);

    // 2. GitHub redirects to login, session, 2FA
    for (const stepUrl of [
        'https://github.com/login?return_to=%2Flogin%2Foauth%2Fauthorize',
        'https://github.com/session',
        'https://github.com/sessions/two-factor/app',
        'https://github.com/sessions/verified-device',
        'https://github.com/login/oauth/authorize?client_id=abc',
    ]) {
        const step = evaluateNavigation({
            targetUrl: stepUrl,
            serverOrigin: SERVER_ORIGIN,
            githubOAuthActive: true,
            isRedirect: false,
        });
        assert.equal(step.decision, 'allow', `Expected allow for OAuth step ${stepUrl}`);
        assert.equal(step.nextGithubOAuthActive, true);
    }

    // 3. GitHub App install or repo links are NOT OAuth steps -> external
    for (const nonOAuth of [
        'https://github.com/apps/pbkk-agentic-qa-bot/installations/new',
        'https://github.com/irfansandyy/auto-qa-app',
    ]) {
        const external = evaluateNavigation({
            targetUrl: nonOAuth,
            serverOrigin: SERVER_ORIGIN,
            githubOAuthActive: true,
            isRedirect: false,
        });
        assert.equal(external.decision, 'external', `Expected external for ${nonOAuth}`);
    }

    // 4. GitHub redirects back to /settings/github/callback -> clears githubOAuthActive
    const callback = evaluateNavigation({
        targetUrl: `${SERVER_ORIGIN}/settings/github/callback?code=123&state=xyz`,
        serverOrigin: SERVER_ORIGIN,
        githubOAuthActive: true,
        isRedirect: true,
        currentUrl: 'https://github.com/login/oauth/authorize',
    });
    assert.equal(callback.decision, 'allow');
    assert.equal(callback.nextGithubOAuthActive, false);
});

test('evaluateWindowOpen keeps same-origin evidence in app and sends external links to system browser', () => {
    const evidence = evaluateWindowOpen({
        targetUrl: `${SERVER_ORIGIN}/runs/42/evidence/browser-shot.png`,
        serverOrigin: SERVER_ORIGIN,
    });
    assert.equal(evidence.decision, 'in-app-child');

    const repo = evaluateWindowOpen({
        targetUrl: 'https://github.com/irfansandyy/auto-qa-app/blob/main/README.md',
        serverOrigin: SERVER_ORIGIN,
    });
    assert.equal(repo.decision, 'external');

    const installApp = evaluateWindowOpen({
        targetUrl: 'https://github.com/apps/pbkk-agentic-qa-bot/installations/new',
        serverOrigin: SERVER_ORIGIN,
    });
    assert.equal(installApp.decision, 'external');

    const unsafe = evaluateWindowOpen({
        targetUrl: 'javascript:window.close()',
        serverOrigin: SERVER_ORIGIN,
    });
    assert.equal(unsafe.decision, 'deny');
});

test('isPermissionAllowed permits only clipboard-sanitized-write from serverOrigin', () => {
    assert.equal(isPermissionAllowed({
        permission: 'clipboard-sanitized-write',
        requestingUrl: `${SERVER_ORIGIN}/projects/demo/runs`,
        serverOrigin: SERVER_ORIGIN,
    }), true);

    assert.equal(isPermissionAllowed({
        permission: 'clipboard-sanitized-write',
        requestingUrl: 'https://github.com/login',
        serverOrigin: SERVER_ORIGIN,
    }), false);

    for (const denied of ['media', 'geolocation', 'notifications', 'clipboard-read', 'midi', 'openExternal']) {
        assert.equal(isPermissionAllowed({
            permission: denied,
            requestingUrl: `${SERVER_ORIGIN}/dashboard`,
            serverOrigin: SERVER_ORIGIN,
        }), false, `Expected permission ${denied} to be denied`);
    }
});
