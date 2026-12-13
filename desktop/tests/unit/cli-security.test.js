const test = require('node:test');
const assert = require('node:assert/strict');
const { hasDisallowedDebugArgs, stripDisallowedDebugArgs } = require('../../src/main/cli-security');

test('hasDisallowedDebugArgs detects remote debugging and Node inspect flags', () => {
    assert.equal(hasDisallowedDebugArgs(['--user-data-dir=C:\\tmp']), false);
    assert.equal(hasDisallowedDebugArgs(['--remote-debugging-port=9222']), true);
    assert.equal(hasDisallowedDebugArgs(['--remote-debugging-port', '9222']), true);
    assert.equal(hasDisallowedDebugArgs(['--remote-debugging-pipe']), true);
    assert.equal(hasDisallowedDebugArgs(['--remote-allow-origins=*']), true);
    assert.equal(hasDisallowedDebugArgs(['--inspect']), true);
    assert.equal(hasDisallowedDebugArgs(['--inspect-brk=127.0.0.1:9229']), true);
});

test('stripDisallowedDebugArgs removes debug flags and values while keeping safe args', () => {
    const cleaned = stripDisallowedDebugArgs([
        '--user-data-dir=C:\\tmp\\trace',
        '--remote-debugging-port=9222',
        '--remote-debugging-port',
        '9223',
        '--remote-debugging-pipe',
        '--remote-allow-origins',
        '*',
        '--inspect-brk=9229',
        '--lang=id',
    ]);

    assert.deepEqual(cleaned, [
        '--user-data-dir=C:\\tmp\\trace',
        '--lang=id',
    ]);
});
