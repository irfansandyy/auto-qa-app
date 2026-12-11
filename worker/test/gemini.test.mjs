import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { EventEmitter } from 'node:events';
import http from 'node:http';
import net from 'node:net';
import { Readable } from 'node:stream';
import { fileURLToPath } from 'node:url';
import { briefError, detectThinkingLoop, geminiTurn } from '../gemini.mjs';
import { createServer } from '../server.mjs';

const input = {
  api_key: 'fixture-google-key',
  model: 'gemini-4-hydrogen',
  system: 'Review the authorized fixture.',
  initial: '{}',
  history: [],
  timeout: 10,
  tools: ['navigate', 'inspect_page', 'interact', 'report_bug', 'finish_qa'].map((name) => ({
    name, description: name, parameters: { type: 'object', properties: {} },
  })),
};

function sseResponse(chunks, extraHeaders = {}) {
  const payload = chunks.map((chunk) => `data: ${JSON.stringify(chunk)}\n\n`).join('');
  return new Response(payload, {
    status: 200,
    headers: { 'content-type': 'text/event-stream', ...extraHeaders },
  });
}

test('the authenticated gateway sends both production tool sets to GenerateContent', async (t) => {
  const declarations = JSON.parse(execFileSync('php', ['-r', String.raw`
    require 'vendor/autoload.php';
    echo json_encode([
      App\Services\GuidedBrowserReview::tools(),
      (new ReflectionMethod(App\Services\NativeRepair::class, 'tools'))->invoke(null),
    ], JSON_THROW_ON_ERROR);
  `], { cwd: fileURLToPath(new URL('../../', import.meta.url)) }));
  const requests = [];
  t.mock.method(globalThis, 'fetch', async (url, init) => {
    assert.match(String(url), /generativelanguage\.googleapis\.com\/v1beta\/models\/gemini-4-hydrogen:streamGenerateContent/);
    const body = JSON.parse(init.body);
    requests.push(body);
    const name = body.tools[0].functionDeclarations.at(-1).name;
    return sseResponse([{ candidates: [{ content: { role: 'model', parts: [
      { functionCall: { name, args: { summary: 'Fixture' } } },
    ] } }] }]);
  });
  const token = 'test-worker-token-32-characters-long';
  const server = createServer({ token, manager: {} });
  const turn = (tools) => new Promise((resolve) => {
    const request = Readable.from([Buffer.from(JSON.stringify({ ...input, tools }))]);
    Object.assign(request, {
      method: 'POST', url: '/internal/gemini-turn',
      headers: { authorization: `Bearer ${token}`, 'content-type': 'application/json' },
    });
    const response = Object.assign(new EventEmitter(), {
      writableEnded: false,
      writeHead() {},
      end(body) {
        this.writableEnded = true;
        resolve(JSON.parse(body));
      },
    });
    server.emit('request', request, response);
  });

  assert.equal((await turn(declarations[0])).calls[0].name, 'finish_qa');
  assert.equal((await turn(declarations[1])).calls[0].name, 'finish_repair');
  assert.deepEqual(requests.map((request) => request.tools[0].functionDeclarations),
    declarations.map((tools) => tools.map(({ parameters, ...tool }) => ({ ...tool, parametersJsonSchema: parameters }))));

  const [tool] = declarations[1];
  for (const malformed of [
    [], Array.from({ length: 33 }, (_, index) => ({ ...tool, name: `tool_${index}` })),
    [tool, tool], [{ ...tool, name: 'invalid tool' }], [{ ...tool, description: {} }],
    [{ ...tool, parameters: { type: 'object', properties: [] } }],
    [{ ...tool, parameters: { ...tool.parameters, required: ['not_declared'] } }],
    [{ ...tool, parameters: { type: 'object', properties: { nested: { type: 'array' } } } }],
    ...[{ idle_timeout: 0 }, { idle_timeout: 1201 }].map((bad) => null),
  ]) {
    if (malformed === null) continue;
    assert.deepEqual(await turn(malformed), { error: { status: 400, issue: 'invalid_gateway_request' } });
  }
  assert.equal((await geminiTurn({ ...input, idle_timeout: 1201 })).error.issue, 'invalid_gateway_request');
  assert.equal(requests.length, 2);
});

test('Google SDK sends the exact original signed content before ordered function results', async (t) => {
  const content = { role: 'model', parts: [
    { thought: true, text: 'Private model reasoning', thoughtSignature: 'dGhvdWdodA==' },
    { functionCall: { id: 'inspect-1', name: 'inspect_page', args: {} }, thoughtSignature: 'c2lnbmF0dXJl' },
    { functionCall: { id: 'inspect-2', name: 'inspect_page', args: {} } },
  ] };
  let request;
  t.mock.method(globalThis, 'fetch', async (url, init) => {
    assert.match(String(url), /generativelanguage\.googleapis\.com\/.*:streamGenerateContent/);
    request = JSON.parse(init.body);
    return sseResponse([
      { candidates: [{ content: { role: 'model', parts: [content.parts[0]] } }] },
      { candidates: [{ content: { role: 'model', parts: [content.parts[1], content.parts[2]] }, finishReason: 'STOP' }] },
    ]);
  });
  const first = await geminiTurn(input);
  assert.deepEqual(JSON.parse(first.assistant), content);
  assert.deepEqual(first.calls.map(({ id }) => id), ['inspect-1', 'inspect-2']);

  await geminiTurn({ ...input, history: [{
    assistant: first.assistant,
    results: [
      { name: 'inspect_page', id: 'inspect-1', output: { title: 'Fixture', images: [{ label: 'Mobile', data: 'aW1hZ2U=' }] } },
      { name: 'inspect_page', id: 'inspect-2', output: { title: 'Fixture' } },
    ],
  }] });

  assert.deepEqual(request.contents[1], content);
  assert.equal(request.contents[2].role, 'user');
  assert.deepEqual(request.contents[2].parts.map(({ functionResponse }) => functionResponse.id), ['inspect-1', 'inspect-2']);
  assert.equal(request.contents[2].parts[0].functionResponse.parts[0].inlineData.mimeType, 'image/jpeg');
  assert.equal(request.toolConfig.functionCallingConfig.mode, 'ANY');

  const outOfOrder = await geminiTurn({ ...input, history: [{
    assistant: first.assistant,
    results: [
      { name: 'inspect_page', id: 'inspect-2', output: {} },
      { name: 'inspect_page', id: 'inspect-1', output: {} },
    ],
  }] });
  assert.deepEqual(outOfOrder, { error: { status: 400, issue: 'invalid_gateway_history' } });
});

test('Google regional precondition returns its cause without resending the invalid request', async () => {
  let attempts = 0;
  const result = await geminiTurn(input, () => ({ models: { generateContentStream: async () => {
    attempts++;
    throw Object.assign(new Error(`FAILED_PRECONDITION: User location is not supported. ${input.api_key}`), { status: 400 });
  } } }));

  assert.deepEqual(result, { error: { status: 400, issue: 'region_unavailable' } });
  assert.equal(attempts, 1);
});

test('an upstream schema rejection and project quota include distinct causes', async (t) => {
  const fetch = t.mock.method(globalThis, 'fetch', async () => Response.json(
    { error: { status: 'INVALID_ARGUMENT', message: 'Function declaration schema is unsupported.' } }, { status: 400 },
  ));
  assert.deepEqual(await geminiTurn(input), { error: { status: 400, issue: 'upstream_tool_schema' } });
  fetch.mock.mockImplementation(async () => Response.json(
    { error: { status: 'RESOURCE_EXHAUSTED' } }, { status: 429, headers: { 'Retry-After': '30' } },
  ));
  assert.deepEqual(await geminiTurn(input), { error: { status: 429, issue: 'rate_limit', retry_after: 30 } });
  fetch.mock.mockImplementation(async () => Response.json(
    { error: { status: 'UNAVAILABLE' } }, { status: 503, headers: { 'Retry-After': '12' } },
  ));
  assert.deepEqual(await geminiTurn(input), { error: { status: 503, issue: 'unavailable', retry_after: 12 } });
  fetch.mock.mockImplementation(async () => Response.json(
    { error: { status: 'UNAVAILABLE' } }, { status: 503 },
  ));
  assert.deepEqual(await geminiTurn(input), { error: { status: 503, issue: 'unavailable' } });
});

test('configured gateway base URL and CONNECT proxy route streamed SSE calls without leaking proxy credentials', async (t) => {
  const target = http.createServer((_request, response) => {
    response.writeHead(200, { 'content-type': 'text/event-stream', 'retry-after': '12' });
    response.write(`data: ${JSON.stringify({ candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Inspecting ' }] } }] })}\n\n`);
    response.end(`data: ${JSON.stringify({ candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] })}\n\n`);
  });
  await new Promise((resolve) => target.listen(0, '127.0.0.1', resolve));
  const targetAddress = target.address();

  let sawProxyAuth = null;
  let sawAuthority = null;
  const sockets = new Set();
  const proxy = http.createServer((_req, res) => res.writeHead(405).end());
  proxy.on('connect', (request, clientSocket, head) => {
    sawProxyAuth = request.headers['proxy-authorization'] ?? null;
    sawAuthority = request.url;
    sockets.add(clientSocket);
    const [host, port] = request.url.split(':');
    const upstream = net.connect(Number(port), host, () => {
      clientSocket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
      if (head.length) upstream.write(head);
      upstream.pipe(clientSocket);
      clientSocket.pipe(upstream);
    });
    sockets.add(upstream);
    clientSocket.on('close', () => sockets.delete(clientSocket));
    upstream.on('close', () => sockets.delete(upstream));
    upstream.on('error', () => clientSocket.destroy());
  });
  await new Promise((resolve) => proxy.listen(0, '127.0.0.1', resolve));
  const proxyAddress = proxy.address();

  t.after(() => {
    for (const sock of sockets) sock.destroy();
    target.closeAllConnections?.();
    proxy.closeAllConnections?.();
    target.close();
    proxy.close();
  });

  const events = [];
  const result = await geminiTurn({ ...input, thinking: { thinkingLevel: 'MEDIUM' } }, undefined, {
    baseUrl: `http://127.0.0.1:${targetAddress.port}/gateway`,
    proxyUrl: `http://operator:secret-pass@127.0.0.1:${proxyAddress.port}`,
    onProgress: (event) => events.push(event),
  });

  assert.equal(result.calls[0].name, 'inspect_page');
  assert.equal(result.thoughts, 'Inspecting ');
  assert.equal(events.some((event) => event.type === 'thought' && event.text === 'Inspecting '), true);
  assert.equal(events.some((event) => event.type === 'tool_call' && event.name === 'inspect_page'), true);
  assert.equal(sawAuthority, `127.0.0.1:${targetAddress.port}`);
  assert.equal(sawProxyAuth, `Basic ${Buffer.from('operator:secret-pass').toString('base64')}`);
});

test('long-cooking SSE stream resets idle watchdog per chunk and succeeds past idle_timeout', { timeout: 5000 }, async (t) => {
  t.mock.method(globalThis, 'fetch', async () => {
    const stream = new ReadableStream({
      start(controller) {
        const encoder = new TextEncoder();
        const send = (chunk) => controller.enqueue(encoder.encode(`data: ${JSON.stringify(chunk)}\n\n`));
        setTimeout(() => send({ candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Step 1 ' }] } }] }), 400);
        setTimeout(() => send({ candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Step 2 ' }] } }] }), 850);
        setTimeout(() => {
          send({ candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: { url: '/home' } } }] }, finishReason: 'STOP' }] });
          controller.close();
        }, 1300);
      },
    });
    return new Response(stream, { status: 200, headers: { 'content-type': 'text/event-stream' } });
  });

  const result = await geminiTurn({ ...input, timeout: 6, idle_timeout: 1 });
  assert.equal(result.calls[0].name, 'inspect_page');
  assert.equal(result.thoughts, 'Step 1 Step 2 ');
  const assistant = JSON.parse(result.assistant);
  assert.deepEqual(assistant.parts, [
    { thought: true, text: 'Step 1 Step 2 ' },
    { functionCall: { name: 'inspect_page', args: { url: '/home' } } },
  ]);
});

test('stalled SSE stream aborts cleanly when silent beyond idle_timeout', { timeout: 5000 }, async (t) => {
  t.mock.method(globalThis, 'fetch', (_url, init) => new Promise((resolve) => {
    const stream = new ReadableStream({
      start(controller) {
        init.signal?.addEventListener('abort', () => {
          controller.error(init.signal.reason ?? new DOMException('Stalled', 'TimeoutError'));
        }, { once: true });
      },
    });
    resolve(new Response(stream, { status: 200, headers: { 'content-type': 'text/event-stream' } }));
  }));

  const result = await geminiTurn({ ...input, timeout: 8, idle_timeout: 1 });
  assert.deepEqual(result, { error: { status: null, issue: 'timeout' } });
});

test('server.mjs NDJSON gateway streams thought, tool_call, and result events', async (t) => {
  t.mock.method(globalThis, 'fetch', async () => sseResponse([
    { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Checking controller routes.' }] } }] },
    { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'navigate', args: { url: 'https://example.test/login' } } }] }, finishReason: 'STOP' }] },
  ]));

  const token = 'test-worker-token-32-characters-long';
  const server = createServer({ token, manager: {} });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => {
    server.closeAllConnections?.();
    server.close();
  });

  const res = await http.request({
    hostname: '127.0.0.1',
    port: server.address().port,
    path: '/internal/gemini-turn',
    method: 'POST',
    headers: {
      authorization: `Bearer ${token}`,
      'content-type': 'application/json',
      accept: 'application/x-ndjson',
    },
  });
  const lines = await new Promise((resolve, reject) => {
    res.on('error', reject);
    res.on('response', (response) => {
      assert.match(response.headers['content-type'], /application\/x-ndjson/);
      const chunks = [];
      response.on('data', (chunk) => chunks.push(chunk));
      response.on('end', () => {
        resolve(Buffer.concat(chunks).toString('utf8').trim().split('\n').map((line) => JSON.parse(line)));
      });
    });
    res.end(JSON.stringify(input));
  });

  assert.equal(lines.some((line) => line.type === 'thought' && line.text === 'Checking controller routes.'), true);
  assert.equal(lines.some((line) => line.type === 'tool_call' && line.name === 'navigate' && line.target === 'https://example.test/login'), true);
  const terminal = lines.at(-1);
  assert.equal(terminal.type, 'result');
  assert.equal(terminal.turn.calls[0].name, 'navigate');
});

test('geminiTurn aborts a stalled transport via its hard timeout guard', { timeout: 5000 }, async (t) => {
  t.mock.method(globalThis, 'fetch', (_url, init) => new Promise((_resolve, reject) => {
    init.signal.addEventListener('abort', () => reject(init.signal.reason ?? new DOMException('Aborted', 'TimeoutError')), { once: true });
  }));

  const result = await geminiTurn({ ...input, timeout: 1 }, (options) => ({
    models: {
      generateContentStream: async () => {
        await options.httpOptions.fetch('https://generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:streamGenerateContent', {});
        return (async function* () {})();
      },
    },
  }));

  assert.deepEqual(result, { error: { status: null, issue: 'timeout' } });
});

test('geminiTurn accepts 1200s turn/idle timeouts, allows up to 1800s turn, and rejects >1200s idle_timeout', async (t) => {
  let fetchCalls = 0;
  t.mock.method(globalThis, 'fetch', async () => {
    fetchCalls += 1;
    return sseResponse([
      { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'finish_qa', args: { summary: 'Done' } } }] }, finishReason: 'STOP' }] },
    ]);
  });

  const exact = await geminiTurn({ ...input, timeout: 1200, idle_timeout: 1200 });
  assert.equal(exact.calls[0].name, 'finish_qa');

  const extendedTurn = await geminiTurn({ ...input, timeout: 1800 });
  assert.equal(extendedTurn.calls[0].name, 'finish_qa');

  assert.deepEqual(await geminiTurn({ ...input, timeout: 1200, idle_timeout: 1201 }), { error: { status: 400, issue: 'invalid_gateway_request' } });
  assert.deepEqual(await geminiTurn({ ...input, timeout: 1801, idle_timeout: 1200 }), { error: { status: 400, issue: 'invalid_gateway_request' } });
  assert.equal(fetchCalls, 2);
});

test('server.mjs refreshes active browser sessions on gemini-turn start, progress, and completion', async (t) => {
  t.mock.method(globalThis, 'fetch', async () => sseResponse([
    { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Keeping browser session warm.' }] } }] },
    { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] },
  ]));

  const token = 'test-worker-token-32-characters-long';
  const manager = {
    touchCalls: 0,
    touchActiveSessions() {
      this.touchCalls += 1;
    },
  };
  const server = createServer({ token, manager });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => {
    server.closeAllConnections?.();
    server.close();
  });

  const res = await http.request({
    hostname: '127.0.0.1',
    port: server.address().port,
    path: '/internal/gemini-turn',
    method: 'POST',
    headers: {
      authorization: `Bearer ${token}`,
      'content-type': 'application/json',
      accept: 'application/x-ndjson',
    },
  });
  await new Promise((resolve, reject) => {
    res.on('error', reject);
    res.on('response', (response) => {
      response.on('data', () => {});
      response.on('end', resolve);
    });
    res.end(JSON.stringify(input));
  });

  assert.ok(manager.touchCalls >= 4, `Expected at least 4 touchActiveSessions calls, got ${manager.touchCalls}`);
});

test('geminiTurn enables includeThoughts by default and falls back cleanly on HTTP 400', async () => {
  const configs = [];
  const resultWithNullBase = await geminiTurn(input, () => ({
    models: {
      generateContentStream: async ({ config }) => {
        configs.push(config.thinkingConfig);
        if (configs.length === 1) {
          throw Object.assign(new Error('Unknown field include_thoughts in thinking_config'), { status: 400 });
        }
        return (async function* () {
          yield { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] };
        })();
      },
    },
  }));

  assert.equal(resultWithNullBase.calls[0].name, 'inspect_page');
  assert.deepEqual(configs, [{ includeThoughts: true }, undefined]);

  const objectConfigs = [];
  const resultWithObjectBase = await geminiTurn({ ...input, thinking: { thinkingLevel: 'HIGH' } }, () => ({
    models: {
      generateContentStream: async ({ config }) => {
        objectConfigs.push(config.thinkingConfig);
        if (objectConfigs.length === 1) {
          throw Object.assign(new Error('Invalid thinkingConfig: includeThoughts unsupported'), { status: 400 });
        }
        return (async function* () {
          yield { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] };
        })();
      },
    },
  }));

  assert.equal(resultWithObjectBase.calls[0].name, 'inspect_page');
  assert.deepEqual(objectConfigs, [{ includeThoughts: true, thinkingLevel: 'HIGH' }, { thinkingLevel: 'HIGH' }]);

  const xhighConfigs = [];
  const resultWithXhigh = await geminiTurn({ ...input, thinking: { thinkingLevel: 'XHIGH' }, max_output_tokens: 65536 }, () => ({
    models: {
      generateContentStream: async ({ config }) => {
        xhighConfigs.push({ thinkingConfig: config.thinkingConfig, maxOutputTokens: config.maxOutputTokens });
        if (xhighConfigs.length === 1) {
          throw Object.assign(new Error('Thinking level is unsupported: THINKING_LEVEL_XHIGH'), { status: 400 });
        }
        if (xhighConfigs.length === 2) {
          throw Object.assign(new Error('maxOutputTokens exceeds output token limit'), { status: 400 });
        }
        return (async function* () {
          yield { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] };
        })();
      },
    },
  }));

  assert.equal(resultWithXhigh.calls[0].name, 'inspect_page');
  assert.deepEqual(xhighConfigs, [
    { thinkingConfig: { includeThoughts: true, thinkingLevel: 'XHIGH' }, maxOutputTokens: 65536 },
    { thinkingConfig: { includeThoughts: true, thinkingLevel: 'HIGH' }, maxOutputTokens: 65536 },
    { thinkingConfig: { includeThoughts: true, thinkingLevel: 'HIGH' }, maxOutputTokens: 32768 },
  ]);
});

test('geminiTurn streams full thoughts and assistant_text beyond 5000 chars and flushes partials on error', async () => {
  const longThought = 'T'.repeat(5500);
  const longText = 'R'.repeat(5200);
  const events = [];

  const result = await geminiTurn(input, () => ({
    models: {
      generateContentStream: async () => (async function* () {
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: longThought.slice(0, 2600) }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: longThought.slice(2600) }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ text: longText.slice(0, 2500) }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ text: longText.slice(2500) }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ text: 'Signed text', thoughtSignature: 'c2lnbmVk' }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'finish_qa', args: { summary: 'Done' } } }] }, finishReason: 'STOP' }] };
      })(),
    },
  }), { onProgress: (event) => events.push(event) });

  assert.equal(result.thoughts, longThought);
  assert.equal(result.text, `${longText}Signed text`);
  assert.equal(events.some((event) => event.type === 'thought' && event.text === longThought), true);
  assert.equal(events.some((event) => event.type === 'assistant_text' && event.text === `${longText}Signed text`), true);
  const assistant = JSON.parse(result.assistant);
  assert.deepEqual(assistant.parts, [
    { thought: true, text: longThought },
    { text: longText },
    { text: 'Signed text', thoughtSignature: 'c2lnbmVk' },
    { functionCall: { name: 'finish_qa', args: { summary: 'Done' } } },
  ]);

  const partialEvents = [];
  const errored = await geminiTurn(input, () => ({
    models: {
      generateContentStream: async () => (async function* () {
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Partial ' }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'thought' }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ text: 'Partial ' }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ text: 'answer' }] } }] };
        throw Object.assign(new Error('Stream aborted'), { name: 'AbortError' });
      })(),
    },
  }), { onProgress: (event) => partialEvents.push(event) });

  assert.deepEqual(errored, {
    error: { status: null, issue: 'timeout' },
    thoughts: 'Partial thought',
    text: 'Partial answer',
  });
  assert.equal(partialEvents.some((event) => event.type === 'thought' && event.text === 'Partial thought'), true);
  assert.equal(partialEvents.some((event) => event.type === 'assistant_text' && event.text === 'Partial answer'), true);
});

test('briefError distinguishes daily quota exhaustion from per-minute rate limits without leaking credentials', async (t) => {
  const secretKey = 'AIzaSySecretKeyLeakCheck1234567890';

  const perDayPayload = JSON.stringify({
    error: {
      code: 429,
      status: 'RESOURCE_EXHAUSTED',
      message: `Quota exceeded for ${secretKey}`,
      details: [
        {
          '@type': 'type.googleapis.com/google.rpc.QuotaFailure',
          violations: [{
            quotaId: 'GenerateRequestsPerDayPerProjectPerModel-FreeTier',
            quotaMetric: 'generativelanguage.googleapis.com/generate_content_free_tier_requests',
            quotaValue: '20',
          }],
        },
        {
          '@type': 'type.googleapis.com/google.rpc.RetryInfo',
          retryDelay: '30s',
        },
      ],
    },
  });
  const perDayResult = briefError(Object.assign(new Error(`got status: 429 Too Many Requests. ${perDayPayload}`), { status: 429 }));
  assert.deepEqual(perDayResult, { status: 429, issue: 'daily_quota', retry_after: 30 });
  assert.equal(JSON.stringify(perDayResult).includes(secretKey), false);

  const zeroQuotaPayload = JSON.stringify({
    error: {
      code: 429,
      status: 'RESOURCE_EXHAUSTED',
      message: `Free tier limit: 0 for ${secretKey}`,
      details: [{
        '@type': 'type.googleapis.com/google.rpc.QuotaFailure',
        violations: [{
          quotaId: 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier',
          quotaValue: '0',
        }],
      }],
    },
  });
  const zeroQuotaResult = briefError(Object.assign(new Error(zeroQuotaPayload), { status: 429 }));
  assert.deepEqual(zeroQuotaResult, { status: 429, issue: 'daily_quota' });
  assert.equal(JSON.stringify(zeroQuotaResult).includes(secretKey), false);

  const longRetryResult = briefError(Object.assign(new Error(`RESOURCE_EXHAUSTED for ${secretKey}`), { status: 429 }), '3600');
  assert.deepEqual(longRetryResult, { status: 429, issue: 'daily_quota', retry_after: 3600 });

  const rpmPayload = JSON.stringify({
    error: {
      code: 429,
      status: 'RESOURCE_EXHAUSTED',
      message: `Requests per minute exceeded for ${secretKey}`,
      details: [
        {
          '@type': 'type.googleapis.com/google.rpc.QuotaFailure',
          violations: [{
            quotaId: 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier',
            quotaMetric: 'generativelanguage.googleapis.com/generate_content_free_tier_requests',
            quotaValue: '5',
          }],
        },
        {
          '@type': 'type.googleapis.com/google.rpc.RetryInfo',
          retryDelay: '18.2s',
        },
      ],
    },
  });
  const rpmResult = briefError(Object.assign(new Error(rpmPayload), { status: 429 }));
  assert.deepEqual(rpmResult, { status: 429, issue: 'rate_limit', retry_after: 19 });
  assert.equal(JSON.stringify(rpmResult).includes(secretKey), false);

  const invalidKeyPayload = JSON.stringify({
    error: {
      code: 400,
      status: 'INVALID_ARGUMENT',
      message: `API key not valid: ${secretKey}`,
      details: [{ reason: 'API_KEY_INVALID' }],
    },
  });
  const invalidKeyResult = briefError(Object.assign(new Error(invalidKeyPayload), { status: 400 }));
  assert.deepEqual(invalidKeyResult, { status: 400, issue: 'invalid_api_key' });
  assert.equal(JSON.stringify(invalidKeyResult).includes(secretKey), false);

  // Also verify end-to-end through geminiTurn().
  t.mock.method(globalThis, 'fetch', async () => new Response(perDayPayload, {
    status: 429,
    headers: { 'content-type': 'application/json' },
  }));
  const turnResult = await geminiTurn({ ...input, api_key: secretKey });
  assert.deepEqual(turnResult, { error: { status: 429, issue: 'daily_quota', retry_after: 30 } });
  assert.equal(JSON.stringify(turnResult).includes(secretKey), false);
});

test('briefError classifies undici HeadersTimeoutError and BodyTimeoutError causes as timeout', () => {
  const headersTimeout = Object.assign(new TypeError('fetch failed'), {
    cause: Object.assign(new Error('Headers Timeout Error'), {
      name: 'HeadersTimeoutError',
      code: 'UND_ERR_HEADERS_TIMEOUT',
    }),
  });
  assert.deepEqual(briefError(headersTimeout), { status: null, issue: 'timeout' });

  const bodyTimeout = Object.assign(new TypeError('fetch failed'), {
    cause: Object.assign(new Error('Body Timeout Error'), {
      name: 'BodyTimeoutError',
      code: 'UND_ERR_BODY_TIMEOUT',
    }),
  });
  assert.deepEqual(briefError(bodyTimeout), { status: null, issue: 'timeout' });
});

test('direct Node http transport streams SSE responses cleanly without undici fetch wrapper', async (t) => {
  const sseChunk = `data: ${JSON.stringify({
    candidates: [{
      content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] },
      finishReason: 'STOP',
    }],
  })}\n\n`;
  const upstream = http.createServer((req, res) => {
    res.writeHead(200, { 'content-type': 'text/event-stream; charset=utf-8' });
    setTimeout(() => {
      res.write(sseChunk);
      res.end();
    }, 50);
  });
  await new Promise((resolve) => upstream.listen(0, '127.0.0.1', resolve));
  t.after(() => {
    upstream.closeAllConnections?.();
    upstream.close();
  });

  const baseUrl = `http://127.0.0.1:${upstream.address().port}`;
  const result = await geminiTurn({ ...input, timeout: 15, idle_timeout: 15 }, undefined, { baseUrl });
  assert.equal(result.error, undefined);
  assert.equal(result.calls[0].name, 'inspect_page');
});

test('geminiTurn validates optional max_thinking_seconds and max_thought_chars limits', async (t) => {
  t.mock.method(globalThis, 'fetch', async () => sseResponse([
    { candidates: [{ content: { role: 'model', parts: [
      { thought: true, text: 'Inspecting the navigation bar layout quickly before acting.' },
      { functionCall: { name: 'inspect_page', args: {} } },
    ] }, finishReason: 'STOP' }] },
  ]));

  for (const invalid of [
    { max_thinking_seconds: 0 },
    { max_thinking_seconds: 1201 },
    { max_thinking_seconds: 1.5 },
    { max_thought_chars: 499 },
    { max_thought_chars: 200_001 },
  ]) {
    assert.deepEqual(await geminiTurn({ ...input, ...invalid }), { error: { status: 400, issue: 'invalid_gateway_request' } });
  }

  const ok = await geminiTurn({ ...input, max_thinking_seconds: 45, max_thought_chars: 16_000 });
  assert.equal(ok.error, undefined);
  assert.equal(ok.calls[0].name, 'inspect_page');
});

test('geminiTurn aborts repetitive thought loops and returns partial thoughts with thinking_loop issue', async () => {
  const repeatedSentence = 'Let me double check the search filter input on the dashboard page again before interacting. ';
  assert.equal(detectThinkingLoop(repeatedSentence.repeat(3)), true);
  assert.equal(detectThinkingLoop('**Checking input state**\nAnalyzing element.\n'.repeat(4)), true);
  assert.equal(detectThinkingLoop('T'.repeat(5500)), false);

  let streamCancelled = false;
  const result = await geminiTurn(input, () => ({
    models: {
      generateContentStream: async () => (async function* () {
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: repeatedSentence }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: repeatedSentence }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: repeatedSentence }] } }] };
        streamCancelled = true;
        yield { candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] }, finishReason: 'STOP' }] };
      })(),
    },
  }));

  assert.deepEqual(result.error, { status: null, issue: 'thinking_loop' });
  assert.equal(streamCancelled, false);
  assert.match(result.thoughts, /search filter input/);
});

test('geminiTurn aborts heading-cycle thought loops before reaching functionCall', async () => {
  const headingCycle = '**Checking dashboard search box**\nStill thinking through options.\n\n';
  const result = await geminiTurn(input, () => ({
    models: {
      generateContentStream: async () => (async function* () {
        for (let i = 0; i < 4; i++) {
          yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: headingCycle }] } }] };
        }
      })(),
    },
  }));

  assert.deepEqual(result.error, { status: null, issue: 'thinking_loop' });
  assert.match(result.thoughts, /Checking dashboard search box/);
});

test('geminiTurn aborts runaway thoughts exceeding max_thought_chars or max_thinking_seconds with thinking_timeout', async (t) => {
  const chunkA = 'Checking unique dashboard route details first: alpha bravo charlie delta echo foxtrot golf hotel india juliet. ';
  const chunkB = 'Evaluating responsive table columns second: kilo lima mike november oscar papa quebec romeo sierra tango. ';
  const chunkC = 'Inspecting sidebar navigation links third: uniform victor whiskey xray yankee zulu one two three four. ';
  const overLimit = (chunkA + chunkB + chunkC).repeat(2);

  const charLimited = await geminiTurn({ ...input, max_thought_chars: 550 }, () => ({
    models: {
      generateContentStream: async () => (async function* () {
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: overLimit.slice(0, 300) }] } }] };
        yield { candidates: [{ content: { role: 'model', parts: [{ thought: true, text: overLimit.slice(300) }] } }] };
      })(),
    },
  }));

  assert.deepEqual(charLimited.error, { status: null, issue: 'thinking_timeout' });
  assert.ok(charLimited.thoughts.length >= 550);

  t.mock.method(globalThis, 'fetch', (_url, init) => new Promise((resolve) => {
    const encoder = new TextEncoder();
    let timer = null;
    const stream = new ReadableStream({
      start(controller) {
        controller.enqueue(encoder.encode(`data: ${JSON.stringify({
          candidates: [{ content: { role: 'model', parts: [{ thought: true, text: 'Starting long continuous thought stream without calling any tool yet.' }] } }],
        })}\n\n`));
        timer = setInterval(() => {
          try {
            controller.enqueue(encoder.encode(`data: ${JSON.stringify({
              candidates: [{ content: { role: 'model', parts: [{ thought: true, text: ` Step ${Date.now()}.` }] } }],
            })}\n\n`));
          } catch { /* stream closed */ }
        }, 250);
        init.signal?.addEventListener('abort', () => {
          clearInterval(timer);
          controller.error(init.signal.reason ?? new DOMException('Thinking timeout', 'TimeoutError'));
        }, { once: true });
      },
      cancel() {
        clearInterval(timer);
      },
    });
    resolve(new Response(stream, { status: 200, headers: { 'content-type': 'text/event-stream' } }));
  }));

  const timeLimited = await geminiTurn({ ...input, timeout: 6, idle_timeout: 5, max_thinking_seconds: 1 });
  assert.deepEqual(timeLimited.error, { status: null, issue: 'thinking_timeout' });
  assert.match(timeLimited.thoughts, /Starting long continuous thought stream/);
});
