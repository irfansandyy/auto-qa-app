import { GoogleGenAI } from '@google/genai';
import http from 'node:http';
import https from 'node:https';
import { Readable } from 'node:stream';
import tls from 'node:tls';

const functionName = /^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/;
const object = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

function validSchema(schema, depth = 0) {
  if (!object(schema) || depth > 5) return false;
  const { type, description, properties, required, additionalProperties, items, enum: values } = schema;
  if (description !== undefined && (typeof description !== 'string' || description.length > 2048)) return false;
  const keys = Object.keys(schema).filter((key) => key !== 'type' && key !== 'description');

  if (type === 'object') {
    if (!keys.every((key) => ['properties', 'required', 'additionalProperties'].includes(key))
      || !object(properties) || Object.keys(properties).length > 32
      || (additionalProperties !== undefined && typeof additionalProperties !== 'boolean')) return false;
    return (required === undefined || (Array.isArray(required) && new Set(required).size === required.length
      && required.every((name) => typeof name === 'string' && Object.hasOwn(properties, name))))
      && Object.entries(properties).every(([name, property]) => functionName.test(name) && validSchema(property, depth + 1));
  }
  if (type === 'array') return keys.every((key) => key === 'items') && validSchema(items, depth + 1);
  if (type === 'string') {
    return keys.every((key) => key === 'enum') && (values === undefined || (Array.isArray(values)
      && values.length > 0 && values.length <= 64 && new Set(values).size === values.length
      && values.every((value) => typeof value === 'string' && value.length <= 256)));
  }
  return ['integer', 'number', 'boolean'].includes(type) && keys.length === 0;
}

function validTools(tools) {
  if (!Array.isArray(tools) || tools.length < 1 || tools.length > 32 || JSON.stringify(tools).length > 131_072) return false;
  const names = new Set();
  for (const tool of tools) {
    if (!object(tool) || typeof tool.name !== 'string' || !functionName.test(tool.name)
      || names.has(tool.name) || typeof tool.description !== 'string' || !tool.description.trim()
      || tool.description.length > 2048 || tool.parameters?.type !== 'object' || !validSchema(tool.parameters)
      || Object.keys(tool).some((key) => !['name', 'description', 'parameters'].includes(key))) return false;
    names.add(tool.name);
  }
  return true;
}

function originalContent(turn) {
  if (!object(turn) || typeof turn.assistant !== 'string' || !Array.isArray(turn.results)) return null;
  let content;
  try { content = JSON.parse(turn.assistant); } catch { return null; }
  if (content?.role !== 'model' || !Array.isArray(content.parts) || !content.parts.every(object)) return null;
  const calls = content.parts.flatMap((part) => part.functionCall ? [part.functionCall] : []);
  if (calls.length === 0 || calls.length !== turn.results.length) return null;
  return calls.every((call, index) => {
    const result = turn.results[index];
    return typeof call.name === 'string' && object(result) && object(result.output)
      && call.name === result.name && (call.id ?? null) === (result.id ?? null);
  }) ? content : null;
}

function toolResultParts(result, visionTools) {
  const output = { ...result.output };
  const images = output.images ?? [];
  delete output.images;
  return {
    functionResponse: {
      name: result.name,
      ...(result.id ? { id: result.id } : {}),
      response: output.error ? output : { output },
      ...(visionTools && images.length ? {
        parts: images.map(({ data, label }) => ({
          inlineData: { mimeType: 'image/jpeg', displayName: label, data },
        })),
      } : {}),
    },
  };
}

function parseErrorPayload(error, body) {
  if (object(error?.error)) return error.error;
  const start = body.indexOf('{');
  const end = body.lastIndexOf('}');
  if (start === -1 || end <= start) return null;
  try {
    const parsed = JSON.parse(body.slice(start, end + 1));
    if (object(parsed?.error)) return parsed.error;
    if (object(parsed)) return parsed;
  } catch { /* ignore non-JSON error messages */ }
  return null;
}

function extractRetryAfterSeconds(payload, body, retryAfter) {
  const headerDelay = /^\d+$/.test(retryAfter ?? '')
    ? Number(retryAfter)
    : (Date.parse(retryAfter) - Date.now()) / 1000;
  let bodyDelay = Number(body.match(/"retryDelay"\s*:\s*"(\d+(?:\.\d+)?)s"/)?.[1]) || 0;
  const details = Array.isArray(payload?.details) ? payload.details : [];
  for (const detail of details) {
    if (typeof detail?.retryDelay === 'string') {
      const match = detail.retryDelay.match(/^(\d+(?:\.\d+)?)s$/);
      if (match) bodyDelay = Math.max(bodyDelay, Number(match[1]));
    }
  }
  return Math.ceil(Math.min(172800, Math.max(0, Number.isFinite(headerDelay) ? headerDelay : 0, bodyDelay)));
}

function classifyQuotaIssue(payload, body, delay) {
  const details = Array.isArray(payload?.details) ? payload.details : [];
  for (const detail of details) {
    const violations = Array.isArray(detail?.violations) ? detail.violations : [];
    for (const violation of violations) {
      const quotaValue = violation?.quotaValue;
      if (quotaValue === '0' || quotaValue === 0) return 'daily_quota';
      const identifier = `${violation?.quotaId ?? ''} ${violation?.quotaMetric ?? ''}`;
      if (/PerDay|RequestsPerDay|GenerateRequestsPerDay|TokensPerDay/i.test(identifier)) {
        return 'daily_quota';
      }
    }
  }
  const message = typeof payload?.message === 'string' ? payload.message : body;
  if (/"quotaValue"\s*:\s*(?:"0"|0)\b/.test(body)
    || /PerDay|RequestsPerDay|GenerateRequestsPerDay|TokensPerDay/i.test(body)
    || /\b(?:per\s*day|daily|requests?\s*per\s*day|rpd)\b|limit:\s*0\b/i.test(message)
    || delay > 600) {
    return 'daily_quota';
  }
  return 'rate_limit';
}

function hasInvalidKeyReason(payload, body) {
  const details = Array.isArray(payload?.details) ? payload.details : [];
  for (const detail of details) {
    if (['API_KEY_INVALID', 'API_KEY_SERVICE_BLOCKED', 'API_KEY_REVOKED'].includes(detail?.reason)) {
      return true;
    }
  }
  return /\b(?:API_KEY_INVALID|API_KEY_SERVICE_BLOCKED|API_KEY_REVOKED)\b/.test(body);
}

export function briefError(error, retryAfter) {
  const cause = error?.cause;
  const causeText = cause ? `${cause?.name ?? ''} ${cause?.code ?? ''} ${cause?.message ?? ''}` : '';
  const body = error?.message ?? String(error);
  const status = Number(error?.status) || null;
  const payload = parseErrorPayload(error, body);
  const delay = extractRetryAfterSeconds(payload, body, retryAfter);
  const isQuotaError = status === 429
    || payload?.status === 'RESOURCE_EXHAUSTED'
    || /"status"\s*:\s*"RESOURCE_EXHAUSTED"/.test(body);
  const isTimeoutError = error?.name === 'TimeoutError'
    || error?.name === 'AbortError'
    || cause?.name === 'HeadersTimeoutError'
    || cause?.name === 'BodyTimeoutError'
    || cause?.code === 'UND_ERR_HEADERS_TIMEOUT'
    || cause?.code === 'UND_ERR_BODY_TIMEOUT'
    || /timeout|timed out|abort/i.test(`${body} ${causeText}`);
  const issue = /user location is not supported|location is not supported/i.test(body) ? 'region_unavailable'
    : isQuotaError ? classifyQuotaIssue(payload, body, delay)
      : status === 503 ? 'unavailable'
        : (status === 401 || ((status === 400 || status === 403) && hasInvalidKeyReason(payload, body))) ? 'invalid_api_key'
          : /bill(?:ing)?\b/i.test(body) && (status === 400 || status === 403) ? 'billing_required'
            : status === 404 ? 'model_unavailable'
              : /FAILED_PRECONDITION/i.test(body) ? 'failed_precondition'
                : status === 400 && /schema|functionDeclaration|functionResponse|thought.?signature/i.test(body) ? 'upstream_tool_schema'
                  : status === 400 ? 'invalid_request'
                    : isTimeoutError ? 'timeout' : 'provider_error';
  return { status, issue, ...(delay ? { retry_after: delay } : {}) };
}

function safeBaseUrl(raw) {
  if (typeof raw !== 'string' || !raw.trim()) return undefined;
  try {
    const parsed = new URL(raw.trim());
    const loopback = ['127.0.0.1', '::1', 'localhost'].includes(parsed.hostname);
    if (parsed.protocol === 'https:' || (parsed.protocol === 'http:' && loopback)) {
      return parsed.toString().replace(/\/+$/, '');
    }
  } catch { /* ignore malformed base URL */ }
  return undefined;
}

function safeProxyUrl(raw) {
  if (typeof raw !== 'string' || !raw.trim()) return undefined;
  try {
    const parsed = new URL(raw.trim());
    if (['http:', 'https:'].includes(parsed.protocol) && parsed.hostname) return parsed;
  } catch { /* ignore malformed proxy URL */ }
  return undefined;
}

/**
 * Direct Node http/https streaming fetch without undici's hardcoded 300s
 * headersTimeout / bodyTimeout, allowing deep-thinking models to reason
 * for the full configured hardTimer / idleTimer duration.
 */
function createDirectFetch() {
  return (resource, init = {}) => new Promise((resolve, reject) => {
    const target = new URL(typeof resource === 'string' ? resource : resource instanceof URL ? resource.toString() : resource.url);
    const transport = target.protocol === 'https:' ? https : http;
    const targetPort = target.port ? Number(target.port) : (target.protocol === 'https:' ? 443 : 80);
    const signal = init.signal;
    if (signal?.aborted) {
      reject(signal.reason instanceof Error ? signal.reason : new DOMException('The operation was aborted.', 'AbortError'));
      return;
    }

    let settled = false;
    let activeRequest = null;
    const fail = (error) => {
      if (settled) return;
      settled = true;
      signal?.removeEventListener('abort', onAbort);
      activeRequest?.destroy();
      reject(error);
    };
    const onAbort = () => fail(signal?.reason instanceof Error ? signal.reason : new DOMException('The operation was aborted.', 'AbortError'));
    signal?.addEventListener('abort', onAbort, { once: true });

    const headers = new Headers(init.headers);
    headers.delete('accept-encoding');
    headers.set('connection', 'close');

    const request = transport.request({
      host: target.hostname,
      port: targetPort,
      method: (init.method ?? 'GET').toUpperCase(),
      path: `${target.pathname}${target.search}`,
      headers: Object.fromEntries(headers.entries()),
      agent: false,
    }, (response) => {
      signal?.removeEventListener('abort', onAbort);
      if (settled) return;
      settled = true;
      if (signal?.aborted) {
        response.destroy();
        reject(signal.reason instanceof Error ? signal.reason : new DOMException('The operation was aborted.', 'AbortError'));
        return;
      }
      const responseHeaders = new Headers();
      for (const [key, value] of Object.entries(response.headers)) {
        if (Array.isArray(value)) {
          for (const item of value) responseHeaders.append(key, item);
        } else if (typeof value === 'string') {
          responseHeaders.set(key, value);
        }
      }
      if ([204, 304].includes(response.statusCode ?? 200)) {
        response.resume();
        resolve(new Response(null, { status: response.statusCode ?? 200, statusText: response.statusMessage ?? '', headers: responseHeaders }));
        return;
      }
      const onStreamAbort = () => {
        const abortError = signal?.reason instanceof Error
          ? signal.reason
          : new DOMException('The operation was aborted.', 'AbortError');
        response.destroy(abortError);
        activeRequest?.destroy();
      };
      signal?.addEventListener('abort', onStreamAbort, { once: true });
      const cleanup = () => signal?.removeEventListener('abort', onStreamAbort);
      response.once('close', cleanup);
      response.once('end', cleanup);
      resolve(new Response(Readable.toWeb(response), { status: response.statusCode ?? 200, statusText: response.statusMessage ?? '', headers: responseHeaders }));
    });
    activeRequest = request;
    // Disable Node's default socket timeout; hardTimer and idleTimer control the turn lifecycle.
    request.setTimeout(0);
    request.on('error', (error) => fail(error));
    if (init.body != null) {
      const body = init.body instanceof ArrayBuffer
        ? Buffer.from(init.body)
        : ArrayBuffer.isView(init.body)
          ? Buffer.from(init.body.buffer, init.body.byteOffset, init.body.byteLength)
          : String(init.body);
      request.write(body);
    }
    request.end();
  });
}

function createProxyFetch(proxy) {
  const proxyTransport = proxy.protocol === 'https:' ? https : http;
  const proxyPort = proxy.port ? Number(proxy.port) : (proxy.protocol === 'https:' ? 443 : 80);
  const proxyAuth = proxy.username || proxy.password
    ? `Basic ${Buffer.from(`${decodeURIComponent(proxy.username)}:${decodeURIComponent(proxy.password)}`).toString('base64')}`
    : null;

  return (resource, init = {}) => new Promise((resolve, reject) => {
    const target = new URL(typeof resource === 'string' ? resource : resource instanceof URL ? resource.toString() : resource.url);
    const targetPort = target.port ? Number(target.port) : (target.protocol === 'https:' ? 443 : 80);
    const authority = `${target.hostname}:${targetPort}`;
    const signal = init.signal;
    if (signal?.aborted) {
      reject(new DOMException('The operation was aborted.', 'AbortError'));
      return;
    }

    let settled = false;
    let activeSocket = null;
    let activeRequest = null;
    const fail = (error) => {
      if (settled) return;
      settled = true;
      signal?.removeEventListener('abort', onAbort);
      activeRequest?.destroy();
      activeSocket?.destroy();
      reject(error);
    };
    const onAbort = () => fail(new DOMException('The operation was aborted.', 'AbortError'));
    signal?.addEventListener('abort', onAbort, { once: true });

    const connectRequest = proxyTransport.request({
      host: proxy.hostname,
      port: proxyPort,
      method: 'CONNECT',
      path: authority,
      headers: { host: authority, ...(proxyAuth ? { 'proxy-authorization': proxyAuth } : {}) },
    });
    activeRequest = connectRequest;
    connectRequest.setTimeout(10_000, () => fail(new Error('Proxy connection timed out.')));

    connectRequest.on('connect', (connectResponse, socket) => {
      connectRequest.setTimeout(0);
      activeSocket = socket;
      if (connectResponse.statusCode !== 200) {
        fail(new Error(`Proxy tunnel failed with HTTP ${connectResponse.statusCode}.`));
        return;
      }
      const tunnel = target.protocol === 'https:'
        ? tls.connect({ socket, servername: target.hostname })
        : socket;
      activeSocket = tunnel;
      tunnel.on('error', () => fail(new Error('Upstream proxy tunnel failed.')));
      const transport = target.protocol === 'https:' ? https : http;
      const headers = new Headers(init.headers);
      headers.set('connection', 'close');
      const request = transport.request({
        host: target.hostname,
        port: targetPort,
        method: (init.method ?? 'GET').toUpperCase(),
        path: `${target.pathname}${target.search}`,
        headers: Object.fromEntries(headers.entries()),
        agent: false,
        createConnection: () => tunnel,
      }, (response) => {
        signal?.removeEventListener('abort', onAbort);
        if (settled) return;
        settled = true;
        if (signal?.aborted) {
          response.destroy();
          activeSocket?.destroy();
          reject(new DOMException('The operation was aborted.', 'AbortError'));
          return;
        }
        const responseHeaders = new Headers();
        for (const [key, value] of Object.entries(response.headers)) {
          if (Array.isArray(value)) {
            for (const item of value) responseHeaders.append(key, item);
          } else if (typeof value === 'string') {
            responseHeaders.set(key, value);
          }
        }
        if ([204, 304].includes(response.statusCode ?? 200)) {
          response.resume();
          activeSocket?.destroy();
          resolve(new Response(null, { status: response.statusCode ?? 200, statusText: response.statusMessage ?? '', headers: responseHeaders }));
          return;
        }
        const onStreamAbort = () => {
          const abortError = signal?.reason instanceof Error
            ? signal.reason
            : new DOMException('The operation was aborted.', 'AbortError');
          response.destroy(abortError);
          activeRequest?.destroy();
          activeSocket?.destroy();
        };
        signal?.addEventListener('abort', onStreamAbort, { once: true });
        let cleaned = false;
        const cleanupStream = () => {
          if (cleaned) return;
          cleaned = true;
          signal?.removeEventListener('abort', onStreamAbort);
          activeSocket?.destroy();
        };
        response.once('close', cleanupStream);
        response.once('end', () => signal?.removeEventListener('abort', onStreamAbort));
        resolve(new Response(Readable.toWeb(response), { status: response.statusCode ?? 200, statusText: response.statusMessage ?? '', headers: responseHeaders }));
      });
      activeRequest = request;
      request.on('error', () => fail(new Error('Upstream proxy request failed.')));
      if (init.body != null) {
        const body = init.body instanceof ArrayBuffer ? Buffer.from(init.body) : ArrayBuffer.isView(init.body) ? Buffer.from(init.body.buffer, init.body.byteOffset, init.body.byteLength) : String(init.body);
        request.write(body);
      }
      request.end();
    });

    connectRequest.on('error', () => fail(new Error('Proxy connection failed.')));
    connectRequest.end();
  });
}

const MAX_TURN_TEXT_CHARS = 200_000;
const STREAM_FLUSH_MS = 150;

export function detectThinkingLoop(thoughtText) {
  if (typeof thoughtText !== 'string' || thoughtText.length < 120) {
    return false;
  }

  const normalize = (value) => value.toLowerCase().replace(/\s+/g, ' ').trim();

  const headingCounts = new Map();
  for (const match of thoughtText.matchAll(/\*\*([^*\n]{4,100})\*\*/g)) {
    const heading = normalize(match[1]);
    if (heading.length < 4) continue;
    const count = (headingCounts.get(heading) ?? 0) + 1;
    if (count >= 4) return true;
    headingCounts.set(heading, count);
  }

  const blockCounts = new Map();
  for (const rawBlock of thoughtText.split(/\n+/)) {
    const block = normalize(rawBlock);
    if (block.length < 40 || block.split(' ').length < 5) continue;
    const count = (blockCounts.get(block) ?? 0) + 1;
    if (count >= 3) return true;
    blockCounts.set(block, count);
  }

  const sentenceCounts = new Map();
  for (const rawSentence of thoughtText.split(/(?<=[.!?])\s+|\n+/)) {
    const sentence = normalize(rawSentence);
    if (sentence.length < 40 || sentence.split(' ').length < 6) continue;
    const count = (sentenceCounts.get(sentence) ?? 0) + 1;
    if (count >= 3) return true;
    sentenceCounts.set(sentence, count);
  }

  const words = thoughtText.slice(-3000).toLowerCase().match(/[a-z0-9]+/g) ?? [];
  if (words.length >= 120) {
    const shingleSize = 6;
    const totalShingles = words.length - shingleSize + 1;
    const uniqueShingles = new Set();
    for (let i = 0; i < totalShingles; i++) {
      uniqueShingles.add(words.slice(i, i + shingleSize).join(' '));
    }
    if ((uniqueShingles.size / totalShingles) < 0.45) {
      return true;
    }
  }

  return false;
}

function isPlainThoughtPart(part) {
  if (!object(part) || part.thought !== true || typeof part.text !== 'string' || part.thoughtSignature !== undefined) {
    return false;
  }
  return Object.keys(part).every((key) => key === 'thought' || key === 'text');
}

function isPlainTextPart(part) {
  if (!object(part) || part.thought === true || typeof part.text !== 'string' || part.thoughtSignature !== undefined || part.functionCall !== undefined) {
    return false;
  }
  return Object.keys(part).every((key) => key === 'text' || (key === 'thought' && part.thought === false));
}

function appendPart(parts, part) {
  if (!object(part)) return;
  const prev = parts.at(-1);
  if (isPlainThoughtPart(prev) && isPlainThoughtPart(part)) {
    prev.text += part.text;
    return;
  }
  if (isPlainTextPart(prev) && isPlainTextPart(part)) {
    prev.text += part.text;
    return;
  }
  if (isPlainThoughtPart(part) || isPlainTextPart(part)) {
    parts.push({ ...part });
    return;
  }
  parts.push(part);
}

function safeToolTarget(call) {
  const args = object(call?.args) ? call.args : {};
  for (const key of ['path', 'url', 'query', 'action', 'title']) {
    const value = args[key];
    if (typeof value === 'string' && value.trim()) {
      return value.trim().replace(/[\x00-\x1f\x7f]/g, ' ').slice(0, 120);
    }
  }
  return null;
}

function defaultMaxOutputTokens(model) {
  if (/^gemini-(?:4-|3[.-]|2\.5-)/.test(model)) return 65_536;
  if (/^gemma-4-/.test(model)) return 32_768;
  return 16_384;
}

export async function geminiTurn(input, createClient = (options) => new GoogleGenAI(options), options = {}) {
  const {
    api_key: apiKey,
    model,
    system,
    initial,
    history,
    tools,
    timeout,
    idle_timeout: rawIdleTimeout,
    max_output_tokens: rawMaxOutputTokens,
    max_thinking_seconds: rawMaxThinkingSeconds,
    max_thought_chars: rawMaxThoughtChars,
  } = input;
  const idleTimeout = rawIdleTimeout === undefined ? Math.min(timeout, 1200) : rawIdleTimeout;
  const maxOutputTokens = rawMaxOutputTokens === undefined ? defaultMaxOutputTokens(model) : rawMaxOutputTokens;
  const maxThinkingSeconds = rawMaxThinkingSeconds === undefined ? undefined : rawMaxThinkingSeconds;
  const maxThoughtChars = rawMaxThoughtChars === undefined ? undefined : rawMaxThoughtChars;
  if (typeof apiKey !== 'string' || !/^[^\s\x00-\x1f]{8,512}$/.test(apiKey)
    || typeof model !== 'string' || !/^(?:gemini|gemma)-[a-z0-9][a-z0-9.-]{0,100}$/.test(model)
    || typeof system !== 'string' || typeof initial !== 'string' || !Array.isArray(history)
    || !validTools(tools) || history.length > 360
    || !Number.isInteger(maxOutputTokens) || maxOutputTokens < 1 || maxOutputTokens > 131_072
    || !Number.isInteger(timeout) || timeout < 1 || timeout > 1800
    || !Number.isInteger(idleTimeout) || idleTimeout < 1 || idleTimeout > 1200
    || (maxThinkingSeconds !== undefined && (!Number.isInteger(maxThinkingSeconds) || maxThinkingSeconds < 1 || maxThinkingSeconds > 1200))
    || (maxThoughtChars !== undefined && (!Number.isInteger(maxThoughtChars) || maxThoughtChars < 500 || maxThoughtChars > 200_000))) {
    return { error: { status: 400, issue: 'invalid_gateway_request' } };
  }
  const visionTools = /^gemini-(?:3[.-]|4-)/.test(model);
  const contents = [{ role: 'user', parts: [{ text: initial }] }];
  for (const turn of history) {
    // Do not rebuild model parts. The original signed content must precede its function responses.
    const content = originalContent(turn);
    if (!content) return { error: { status: 400, issue: 'invalid_gateway_history' } };
    contents.push(content);
    contents.push({ role: 'user', parts: turn.results.map((result) => toolResultParts(result, visionTools)) });
  }
  const baseUrl = safeBaseUrl(options.baseUrl ?? process.env.GEMINI_BASE_URL);
  const proxy = safeProxyUrl(options.proxyUrl ?? process.env.GEMINI_PROXY_URL);
  const defaultFetch = typeof globalThis.fetch?.mock === 'object' ? globalThis.fetch : createDirectFetch();
  const transportFetch = typeof options.fetch === 'function'
    ? options.fetch
    : (proxy ? createProxyFetch(proxy) : defaultFetch);
  const onProgress = typeof options.onProgress === 'function' ? options.onProgress : null;
  let retryAfter;
  const streamController = new AbortController();
  let hardTimer = null;
  let idleTimer = null;
  let thinkingTimer = null;
  let heartbeatTimer = null;
  let receivedFunctionCall = false;
  let abortIssue = null;
  const streamStartedAt = Date.now();
  const abortWith = (reason) => {
    if (!streamController.signal.aborted) {
      streamController.abort(reason);
    }
  };
  const touchIdle = () => {
    if (idleTimer !== null) clearTimeout(idleTimer);
    idleTimer = setTimeout(
      () => abortWith(new DOMException('The Gemini stream stalled without progress.', 'TimeoutError')),
      idleTimeout * 1000,
    );
  };
  const onExternalAbort = () => abortWith(new DOMException('Client disconnected.', 'AbortError'));
  if (options.signal) {
    if (options.signal.aborted) {
      return { error: { status: null, issue: 'timeout' } };
    }
    options.signal.addEventListener('abort', onExternalAbort, { once: true });
  }
  hardTimer = setTimeout(
    () => abortWith(new DOMException('The Gemini gateway request timed out.', 'TimeoutError')),
    timeout * 1000 + Math.min(2000, timeout * 500),
  );
  if (maxThinkingSeconds !== undefined) {
    thinkingTimer = setTimeout(() => {
      if (!receivedFunctionCall && abortIssue === null) {
        abortIssue = 'thinking_timeout';
        abortWith(new DOMException('The Gemini model exceeded the thinking time limit.', 'TimeoutError'));
      }
    }, maxThinkingSeconds * 1000);
  }
  touchIdle();
  if (onProgress) {
    heartbeatTimer = setInterval(() => onProgress({ type: 'heartbeat' }), 5000);
  }
  let thoughtText = '';
  let lastThoughtEmit = 0;
  let emittedThoughtLength = 0;
  let assistantText = '';
  let lastTextEmit = 0;
  let emittedTextLength = 0;

  const flushThought = (force = false) => {
    if (!onProgress || thoughtText.length <= emittedThoughtLength) return;
    const isFirst = emittedThoughtLength === 0;
    const now = Date.now();
    if (!force && !isFirst && (now - lastThoughtEmit) < STREAM_FLUSH_MS) return;
    emittedThoughtLength = thoughtText.length;
    lastThoughtEmit = now;
    onProgress({ type: 'thought', text: thoughtText });
  };

  const flushAssistantText = (force = false) => {
    if (!onProgress || assistantText.length <= emittedTextLength) return;
    const isFirst = emittedTextLength === 0;
    const now = Date.now();
    if (!force && !isFirst && (now - lastTextEmit) < STREAM_FLUSH_MS) return;
    emittedTextLength = assistantText.length;
    lastTextEmit = now;
    onProgress({ type: 'assistant_text', text: assistantText });
  };

  try {
    const ai = createClient({ apiKey, apiVersion: 'v1beta', httpOptions: {
      ...(baseUrl ? { baseUrl } : {}),
      timeout: timeout * 1000, retryOptions: { attempts: 1 },
      fetch: async (resource, init = {}) => {
        const signal = init?.signal ? AbortSignal.any([init.signal, streamController.signal]) : streamController.signal;
        const response = await transportFetch(resource, { ...init, signal });
        touchIdle();
        retryAfter = response.headers.get('retry-after');
        return response;
      },
    } });
    const runStream = async (thinkingConfig, outputTokens) => ai.models.generateContentStream({
      model, contents,
      config: {
        systemInstruction: system,
        maxOutputTokens: outputTokens,
        tools: [{ functionDeclarations: tools.map(({ name, description, parameters }) => ({
          name, description, parametersJsonSchema: parameters,
        })) }],
        toolConfig: { functionCallingConfig: { mode: 'ANY' } },
        ...(thinkingConfig ? { thinkingConfig } : {}),
      },
    });
    const baseThinking = object(input.thinking) ? { ...input.thinking } : null;
    let activeThinking = baseThinking ? { includeThoughts: true, ...baseThinking } : { includeThoughts: true };
    let activeMaxOutputTokens = maxOutputTokens;
    let stream;
    for (let configAttempt = 0; configAttempt < 4; configAttempt++) {
      try {
        stream = await runStream(activeThinking, activeMaxOutputTokens);
        break;
      } catch (error) {
        const message = String(error?.message ?? '');
        if (Number(error?.status) !== 400 || configAttempt === 3) {
          throw error;
        }
        if (activeThinking && typeof activeThinking.thinkingLevel === 'string'
          && activeThinking.thinkingLevel.toUpperCase() === 'XHIGH'
          && /thinking[_\s.-]*level|THINKING_LEVEL_XHIGH/i.test(message)) {
          activeThinking = { ...activeThinking, thinkingLevel: 'HIGH' };
          continue;
        }
        if (/max[_\s.-]*output[_\s.-]*tokens|output token limit/i.test(message) && activeMaxOutputTokens > 8_192) {
          activeMaxOutputTokens = activeMaxOutputTokens > 32_768 ? 32_768 : (activeMaxOutputTokens > 16_384 ? 16_384 : 8_192);
          continue;
        }
        if (/include_?thoughts/i.test(message) && activeThinking?.includeThoughts) {
          const { includeThoughts: _omit, ...rest } = activeThinking;
          activeThinking = Object.keys(rest).length > 0 ? rest : undefined;
          continue;
        }
        if (/thinking[_\s.-]*(?:config|budget|level)/i.test(message) && activeThinking) {
          if (activeThinking.includeThoughts) {
            const { includeThoughts: _omit, ...rest } = activeThinking;
            activeThinking = Object.keys(rest).length > 0 ? rest : undefined;
          } else {
            activeThinking = undefined;
          }
          continue;
        }
        throw error;
      }
    }

    const parts = [];
    const calls = [];
    let responseId;
    let finishReason;
    let inputTokens;

    for await (const chunk of stream) {
      touchIdle();
      if (chunk?.responseId) responseId = chunk.responseId;
      if (chunk?.usageMetadata?.promptTokenCount !== undefined) {
        inputTokens = chunk.usageMetadata.promptTokenCount;
      }
      const candidate = chunk?.candidates?.[0];
      if (candidate?.finishReason) finishReason = candidate.finishReason;
      for (const part of candidate?.content?.parts ?? []) {
        appendPart(parts, part);
        if (part?.thought === true && typeof part.text === 'string' && part.text.length > 0) {
          if (thoughtText.length < MAX_TURN_TEXT_CHARS) {
            thoughtText += part.text.slice(0, MAX_TURN_TEXT_CHARS - thoughtText.length);
          }
          flushThought(false);
          if (!receivedFunctionCall) {
            if (detectThinkingLoop(thoughtText)) {
              abortIssue = 'thinking_loop';
              abortWith(new DOMException('The Gemini model entered a thinking loop.', 'AbortError'));
              break;
            }
            if ((maxThoughtChars !== undefined && thoughtText.length >= maxThoughtChars)
              || (maxThinkingSeconds !== undefined && (Date.now() - streamStartedAt) >= maxThinkingSeconds * 1000)) {
              abortIssue = 'thinking_timeout';
              abortWith(new DOMException('The Gemini model exceeded the thinking limit.', 'TimeoutError'));
              break;
            }
          }
        } else if (part?.thought !== true && typeof part?.text === 'string' && !part?.functionCall && part.text.length > 0) {
          if (assistantText.length < MAX_TURN_TEXT_CHARS) {
            assistantText += part.text.slice(0, MAX_TURN_TEXT_CHARS - assistantText.length);
          }
          flushAssistantText(false);
        }
        if (part?.functionCall) {
          receivedFunctionCall = true;
          if (thinkingTimer !== null) {
            clearTimeout(thinkingTimer);
            thinkingTimer = null;
          }
          flushThought(true);
          flushAssistantText(true);
          const call = part.functionCall;
          calls.push({ name: call.name, id: call.id ?? null, arguments: call.args ?? {} });
          onProgress?.({ type: 'tool_call', name: call.name, target: safeToolTarget(call) });
        }
      }
      if (abortIssue !== null) {
        break;
      }
    }
    flushThought(true);
    flushAssistantText(true);
    if (abortIssue !== null) {
      return {
        error: { status: null, issue: abortIssue },
        ...(thoughtText ? { thoughts: thoughtText } : {}),
        ...(assistantText ? { text: assistantText } : {}),
      };
    }

    return {
      assistant: parts.length ? JSON.stringify({ role: 'model', parts }) : null, calls,
      thoughts: thoughtText || null,
      text: assistantText || null,
      response_id: responseId, finish_reason: finishReason,
      input_tokens: inputTokens,
    };
  } catch (error) {
    flushThought(true);
    flushAssistantText(true);
    const failure = abortIssue !== null ? { status: null, issue: abortIssue } : briefError(error, retryAfter);
    return {
      error: failure,
      ...(thoughtText ? { thoughts: thoughtText } : {}),
      ...(assistantText ? { text: assistantText } : {}),
    };
  } finally {
    clearTimeout(hardTimer);
    if (idleTimer !== null) clearTimeout(idleTimer);
    if (thinkingTimer !== null) clearTimeout(thinkingTimer);
    if (heartbeatTimer !== null) clearInterval(heartbeatTimer);
    options.signal?.removeEventListener('abort', onExternalAbort);
  }
}
