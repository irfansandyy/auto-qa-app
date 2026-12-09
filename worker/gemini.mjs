import { GoogleGenAI } from '@google/genai';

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

function briefError(error, apiKey) {
  const body = error.message ?? String(error);
  const safeBody = body.replaceAll(apiKey, '[redacted]')
    .replace(/\b(?:Bearer\s+[^\s"',]+|AIza[\w-]{20,}|AQ\.[\w-]{20,}|gh[opsu]_[\w-]{15,}|sk-[\w-]{15,})/gi, '[redacted]')
    .slice(0, 8000);
  const status = Number(error.status) || null;
  const issue = /user location is not supported|location is not supported/i.test(body) ? 'region_unavailable'
    : /bill(?:ing)?\b/i.test(body) && status === 400 ? 'billing_required'
      : /FAILED_PRECONDITION/i.test(body) ? 'failed_precondition'
        : status === 429 ? 'rate_limit'
          : status === 400 ? 'invalid_request'
            : /timeout|timed out|abort/i.test(body) ? 'timeout' : 'provider_error';
  return { status, issue, body: safeBody };
}

export async function geminiTurn(input, createClient = (options) => new GoogleGenAI(options)) {
  const { api_key: apiKey, model, system, initial, history, tools, timeout } = input;
  if (typeof apiKey !== 'string' || !/^[^\s\x00-\x1f]{8,512}$/.test(apiKey)
    || typeof model !== 'string' || !/^(?:gemini|gemma)-[a-z0-9][a-z0-9.-]{0,100}$/.test(model)
    || typeof system !== 'string' || typeof initial !== 'string' || !Array.isArray(history)
    || !Array.isArray(tools) || tools.length !== 5 || history.length > 180
    || !Number.isInteger(timeout) || timeout < 1 || timeout > 900) {
    return { error: { status: 400, issue: 'invalid_gateway_request' } };
  }
  const visionTools = /^gemini-(?:3[.-]|4-)/.test(model);
  const contents = [{ role: 'user', parts: [{ text: initial }] }];
  for (const turn of history) {
    // Do not rebuild model parts. The original signed content must precede its function responses.
    contents.push(JSON.parse(turn.assistant));
    contents.push({ role: 'user', parts: turn.results.map((result) => toolResultParts(result, visionTools)) });
  }
  try {
    const ai = createClient({ apiKey, apiVersion: 'v1beta', httpOptions: { timeout: timeout * 1000, retryOptions: { attempts: 1 } } });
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
    const { body, ...failure } = briefError(error, apiKey);
    console.error('Gemini tool turn failed:', { model, ...failure, provider_error: body });
    return { error: failure };
  }
}
