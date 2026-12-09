import { GoogleGenAI } from '@google/genai';
import http from 'node:http';
import https from 'node:https';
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
  if (!Array.isArray(tools) || tools.length < 1 || tools.length > 32 || JSON.stringify(tools).length > 65_536) return false;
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

function briefError(error, retryAfter) {
  const body = error.message ?? String(error);
  const status = Number(error.status) || null;
  const issue = /user location is not supported|location is not supported/i.test(body) ? 'region_unavailable'
    : status === 429 ? 'rate_limit'
      : /bill(?:ing)?\b/i.test(body) && (status === 400 || status === 403) ? 'billing_required'
        : status === 404 ? 'model_unavailable'
          : /FAILED_PRECONDITION/i.test(body) ? 'failed_precondition'
            : status === 400 && /schema|functionDeclaration|functionResponse|thought.?signature/i.test(body) ? 'upstream_tool_schema'
              : status === 400 ? 'invalid_request'
                : /timeout|timed out|abort/i.test(body) ? 'timeout' : 'provider_error';
  const headerDelay = /^\d+$/.test(retryAfter ?? '') ? Number(retryAfter) : (Date.parse(retryAfter) - Date.now()) / 1000;
  const bodyDelay = Number(body.match(/"retryDelay"\s*:\s*"(\d+(?:\.\d+)?)s"/)?.[1]);
  const delay = Math.ceil(Math.min(86400, Math.max(0, headerDelay || 0, bodyDelay || 0)));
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

    connectRequest.on('connect', (connectResponse, socket) => {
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
        const chunks = [];
        response.on('data', (chunk) => chunks.push(chunk));
        response.on('end', () => {
          signal?.removeEventListener('abort', onAbort);
          if (settled) return;
          settled = true;
          const responseHeaders = new Headers();
          for (const [key, value] of Object.entries(response.headers)) {
            if (Array.isArray(value)) {
              for (const item of value) responseHeaders.append(key, item);
            } else if (typeof value === 'string') {
              responseHeaders.set(key, value);
            }
          }
          const body = [204, 304].includes(response.statusCode ?? 200) ? null : Buffer.concat(chunks);
          activeSocket?.destroy();
          resolve(new Response(body, { status: response.statusCode ?? 200, statusText: response.statusMessage ?? '', headers: responseHeaders }));
        });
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

export async function geminiTurn(input, createClient = (options) => new GoogleGenAI(options), options = {}) {
  const { api_key: apiKey, model, system, initial, history, tools, timeout } = input;
  if (typeof apiKey !== 'string' || !/^[^\s\x00-\x1f]{8,512}$/.test(apiKey)
    || typeof model !== 'string' || !/^(?:gemini|gemma)-[a-z0-9][a-z0-9.-]{0,100}$/.test(model)
    || typeof system !== 'string' || typeof initial !== 'string' || !Array.isArray(history)
    || !validTools(tools) || history.length > 180
    || !Number.isInteger(timeout) || timeout < 1 || timeout > 900) {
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
  const transportFetch = proxy ? createProxyFetch(proxy) : fetch;
  let retryAfter;
  try {
    const ai = createClient({ apiKey, apiVersion: 'v1beta', httpOptions: {
      ...(baseUrl ? { baseUrl } : {}),
      timeout: timeout * 1000, retryOptions: { attempts: 1 },
      fetch: async (...args) => {
        const response = await transportFetch(...args);
        retryAfter = response.headers.get('retry-after');
        return response;
      },
    } });
    const response = await ai.models.generateContent({
      model, contents,
      config: {
        systemInstruction: system,
        tools: [{ functionDeclarations: tools.map(({ name, description, parameters }) => ({
          name, description, parametersJsonSchema: parameters,
        })) }],
        toolConfig: { functionCallingConfig: { mode: 'ANY' } },
        ...(input.thinking ? { thinkingConfig: input.thinking } : {}),
      },
    });
    const candidate = response.candidates?.[0];
    const content = candidate?.content;
    const calls = (content?.parts ?? []).flatMap(({ functionCall: call }) => call ? [{
      name: call.name, id: call.id ?? null, arguments: call.args ?? {},
    }] : []);
    return {
      assistant: content ? JSON.stringify(content) : null, calls,
      response_id: response.responseId, finish_reason: candidate?.finishReason,
      input_tokens: response.usageMetadata?.promptTokenCount,
    };
  } catch (error) {
    const failure = briefError(error, retryAfter);
    return { error: failure };
  }
}
