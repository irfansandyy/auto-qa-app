import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import http from 'node:http';
import net from 'node:net';
import { Readable } from 'node:stream';
import { fileURLToPath } from 'node:url';
import { geminiTurn } from '../gemini.mjs';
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
    assert.match(String(url), /generativelanguage\.googleapis\.com\/v1beta\/models\/gemini-4-hydrogen:generateContent/);
    const body = JSON.parse(init.body);
    requests.push(body);
    const name = body.tools[0].functionDeclarations.at(-1).name;
    return Response.json({ candidates: [{ content: { role: 'model', parts: [
      { functionCall: { name, args: { summary: 'Fixture' } } },
    ] } }] });
  });
  const token = 'test-worker-token-32-characters-long';
  const server = createServer({ token, manager: {} });
  const turn = (tools) => new Promise((resolve) => {
    const request = Readable.from([Buffer.from(JSON.stringify({ ...input, tools }))]);
    Object.assign(request, {
      method: 'POST', url: '/internal/gemini-turn',
      headers: { authorization: `Bearer ${token}`, 'content-type': 'application/json' },
    });
    server.emit('request', request, { writeHead() {}, end: (body) => resolve(JSON.parse(body)) });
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
  ]) {
    assert.deepEqual(await turn(malformed), { error: { status: 400, issue: 'invalid_gateway_request' } });
  }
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
    assert.match(String(url), /generativelanguage\.googleapis\.com\/.*:generateContent/);
    request = JSON.parse(init.body);
    return Response.json({ candidates: [{ content, finishReason: 'STOP' }] });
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
  const result = await geminiTurn(input, () => ({ models: { generateContent: async () => {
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
});

test('configured gateway base URL and CONNECT proxy route native calls without leaking proxy credentials', async (t) => {
  const target = http.createServer((request, response) => {
    response.writeHead(200, { 'content-type': 'application/json', 'retry-after': '12' });
    response.end(JSON.stringify({
      candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'inspect_page', args: {} } }] } }],
    }));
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

  const result = await geminiTurn(input, undefined, {
    baseUrl: `http://127.0.0.1:${targetAddress.port}/gateway`,
    proxyUrl: `http://operator:secret-pass@127.0.0.1:${proxyAddress.port}`,
  });

  assert.equal(result.calls[0].name, 'inspect_page');
  assert.equal(sawAuthority, `127.0.0.1:${targetAddress.port}`);
  assert.equal(sawProxyAuth, `Basic ${Buffer.from('operator:secret-pass').toString('base64')}`);
});
