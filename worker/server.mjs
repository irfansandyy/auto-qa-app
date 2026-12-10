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
    const reference = request.headers['x-trace-diagnostic'];
    const safeNumber = (value) => typeof value === 'string' && /^[0-9]{1,16}$/.test(value) ? Number(value) : undefined;
    const trace = typeof reference === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(reference) ? {
      diagnostic_id: reference,
      project_slug: /^[a-z0-9-]{1,120}$/.test(request.headers['x-trace-project'] ?? '') ? request.headers['x-trace-project'] : undefined,
      run_id: safeNumber(request.headers['x-trace-run']),
      run_number: safeNumber(request.headers['x-trace-run-number']),
      attempt: safeNumber(request.headers['x-trace-attempt']),
    } : null;
    const started = performance.now();
    let stage = 'request';
    const log = (outcome, status) => {
      if (trace || status >= 500) console[outcome === 'rejected' ? 'error' : 'log'](JSON.stringify({
        event: 'trace.browser', ...trace, stage, outcome, http_status: status, duration_ms: Math.round(performance.now() - started),
      }));
    };
    try {
      const path = new URL(request.url, 'http://worker.invalid').pathname;
      if (request.method === 'POST' && path === '/internal/gemini-turn') {
        stage = 'gemini_turn';
        const { geminiTurn } = await import('./gemini.mjs');
        const payload = await readJson(request, 8 * 1024 * 1024);
        const clientAbort = new AbortController();
        const onClose = () => {
          if (!response.writableEnded) {
            clientAbort.abort();
          }
        };
        response.on('close', onClose);
        try {
          manager?.touchActiveSessions?.();
          if (/\bapplication\/x-ndjson\b/i.test(request.headers.accept ?? '')) {
            response.writeHead(200, {
              'content-type': 'application/x-ndjson; charset=utf-8',
              'cache-control': 'no-store',
              'x-content-type-options': 'nosniff',
              'x-accel-buffering': 'no',
            });
            const turn = await geminiTurn(payload, undefined, {
              signal: clientAbort.signal,
              onProgress: (event) => {
                manager?.touchActiveSessions?.();
                if (!response.writableEnded) {
                  response.write(`${JSON.stringify(event)}\n`);
                }
              },
            });
            log(turn.error?.issue ?? 'completed', turn.error?.status ?? 200);
            if (!response.writableEnded) {
              response.end(`${JSON.stringify({ type: 'result', turn })}\n`);
            }
            return;
          }
          const turn = await geminiTurn(payload, undefined, { signal: clientAbort.signal });
          log(turn.error?.issue ?? 'completed', turn.error?.status ?? 200);
          return send(200, turn);
        } finally {
          manager?.touchActiveSessions?.();
          response.off('close', onClose);
        }
      }
      if (request.method === 'GET' && path === '/health') return send(200, await manager.health());
      if (request.method === 'POST' && path === '/sessions') {
        stage = 'session_start';
        const settings = await readJson(request);
        if ('read_only' in settings && typeof settings.read_only !== 'boolean') throw new PolicyError('Read-only mode must be a boolean.', 400);
        if ('profile' in settings && (settings.profile !== 'guided' || settings.read_only === true)) {
          throw new PolicyError('The guided profile cannot be combined with read-only mode.', 400);
        }
        if ('allow_test_writes' in settings && (settings.profile !== 'guided' || typeof settings.allow_test_writes !== 'boolean')) {
          throw new PolicyError('Test writes must be a boolean option for the guided profile.', 400);
        }
        const session = await manager.start(settings);
        log('started', 201);
        return send(201, session);
      }
      const match = path.match(/^\/sessions\/([a-zA-Z0-9-]+)(\/action)?$/);
      if (!match) return send(404, { error: 'Browser worker endpoint was not found.' });
      const id = match[1];
      if (request.method === 'GET' && !match[2]) return send(200, { snapshot: await manager.snapshot(id) });
      if (request.method === 'DELETE' && !match[2]) {
        stage = 'session_close';
        const result = await manager.close(id);
        log('finished', 200);
        return send(200, result);
      }
      if (request.method === 'POST' && match[2]) {
        stage = 'session_action';
        return send(200, await manager.act(id, await readJson(request)));
      }
      return send(405, { error: 'This method is not supported.' });
    } catch (error) {
      log('rejected', error.status ?? 500);
      return send(error.status ?? 500, { error: error instanceof PolicyError ? error.message : 'The browser operation failed. Check the private worker log.' });
    }
  });
}
