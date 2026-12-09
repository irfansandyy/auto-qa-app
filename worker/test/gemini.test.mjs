import test from 'node:test';
import assert from 'node:assert/strict';
import { geminiTurn } from '../gemini.mjs';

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
});

test('Google regional precondition returns its cause without resending the invalid request', async (t) => {
  t.mock.method(console, 'error', () => {});
  let attempts = 0;
  const result = await geminiTurn(input, () => ({ models: { generateContent: async () => {
    attempts++;
    throw Object.assign(new Error(`FAILED_PRECONDITION: User location is not supported. ${input.api_key}`), { status: 400 });
  } } }));

  assert.deepEqual(result, { error: { status: 400, issue: 'region_unavailable' } });
  assert.equal(attempts, 1);
  assert.doesNotMatch(JSON.stringify(console.error.mock.calls[0].arguments), new RegExp(input.api_key));
});
