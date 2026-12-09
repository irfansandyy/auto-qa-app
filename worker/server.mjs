import { createServer as createHttpServer } from 'node:http';
import { timingSafeEqual } from 'node:crypto';
import { PolicyError } from './policy.mjs';

function authorized(header, token) {
  const expected = Buffer.from(`Bearer ${token}`);
  const actual = Buffer.from(header ?? '');
  return expected.length === actual.length && timingSafeEqual(expected, actual);
}

async function readJson(request, maximumBytes = 65_536) {
  if (!/^application\/json(?:\s*;|$)/i.test(request.headers['content-type'] ?? '')) throw new PolicyError('Content-Type must be application/json.', 415);
  const chunks = [];
  let bytes = 0;
  for await (const chunk of request) {
    bytes += chunk.length;
    if (bytes > maximumBytes) throw new PolicyError('Request body is too large.', 413);
    chunks.push(chunk);
  }
  try {
    const value = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error();
    return value;
  } catch { throw new PolicyError('Request body must be a JSON object.', 400); }
}

export function createServer({ token, manager }) {
  if (typeof token !== 'string' || token.length < 24) throw new Error('BROWSER_WORKER_TOKEN must be configured with at least 24 characters.');
  return createHttpServer(async (request, response) => {
    const send = (status, body) => {
      response.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' });
      response.end(JSON.stringify(body));
    };
    if (!authorized(request.headers.authorization, token)) return send(401, { error: 'Browser worker authentication failed.' });
    try {
      const path = new URL(request.url, 'http://worker.invalid').pathname;
      if (request.method === 'POST' && path === '/internal/gemini-turn') {
        const { geminiTurn } = await import('./gemini.mjs');
        return send(200, await geminiTurn(await readJson(request, 8 * 1024 * 1024)));
      }
      if (request.method === 'GET' && path === '/health') return send(200, await manager.health());
      if (request.method === 'POST' && path === '/sessions') {
        const settings = await readJson(request);
        if ('read_only' in settings && typeof settings.read_only !== 'boolean') throw new PolicyError('Read-only mode must be a boolean.', 400);
        if ('profile' in settings && (settings.profile !== 'guided' || settings.read_only === true)) {
          throw new PolicyError('The guided profile cannot be combined with read-only mode.', 400);
        }
        if ('allow_test_writes' in settings && (settings.profile !== 'guided' || typeof settings.allow_test_writes !== 'boolean')) {
          throw new PolicyError('Test writes must be a boolean option for the guided profile.', 400);
        }
        return send(201, await manager.start(settings));
      }
      const match = path.match(/^\/sessions\/([a-zA-Z0-9-]+)(\/action)?$/);
      if (!match) return send(404, { error: 'Browser worker endpoint was not found.' });
      const id = match[1];
      if (request.method === 'GET' && !match[2]) return send(200, { snapshot: await manager.snapshot(id) });
      if (request.method === 'DELETE' && !match[2]) return send(200, await manager.close(id));
      if (request.method === 'POST' && match[2]) return send(200, await manager.act(id, await readJson(request)));
      return send(405, { error: 'This method is not supported.' });
    } catch (error) {
      // Browser exceptions may include page-supplied content and credentials.
      // Policy errors are curated; all other details stay in private worker logs.
      if (!(error instanceof PolicyError)) console.error('Browser worker operation failed:', error.name);
      return send(error.status ?? 500, { error: error instanceof PolicyError ? error.message : 'The browser operation failed. Check the private worker log.' });
    }
  });
}
