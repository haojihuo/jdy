import { config } from "./config.js";
import { mockApi } from "./mock-api.js";

export class ApiError extends Error {
  constructor(message, details = {}) {
    super(message);
    Object.assign(this, details);
  }
}

const qs = q => {
  const p = new URLSearchParams();
  Object.entries(q || {}).forEach(([k, v]) => {
    if (v !== "" && v != null) p.set(k, v);
  });
  return p.toString();
};

/** 幂等键：HTTPS/localhost 用 randomUUID；局域网 HTTP 等非安全上下文走兜底。 */
function newIdempotencyKey() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  if (typeof crypto !== "undefined" && typeof crypto.getRandomValues === "function") {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map(b => b.toString(16).padStart(2, "0")).join("");
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  }
  return `idemp-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

/** bootstrap 成功后写入，供后续请求补齐 companyId / userId（宿主未提供时）。 */
let authIdentity = { companyId: null, userId: null, token: null };

export function setAuthIdentity({ companyId, userId, token } = {}) {
  authIdentity = {
    companyId: companyId != null && companyId !== "" ? String(companyId) : null,
    userId: userId != null && userId !== "" ? String(userId) : null,
    token: normalizeToken(token)
  };
}

export function clearAuthIdentity() {
  authIdentity = { companyId: null, userId: null, token: null };
}

export function isLocalFrontend() {
  if (config.useMock === true) return true;
  if (config.treatAsLocal === true) return true;
  const host = typeof location !== "undefined" ? location.hostname : "";
  return host === "localhost" || host === "127.0.0.1" || host === "[::1]" || host === "::1";
}

export function isMockMode() {
  return config.useMock === true;
}

function normalizeToken(raw) {
  if (raw == null || raw === "") return null;
  const text = String(raw).trim();
  if (!text) return null;
  return /^bearer\s+/i.test(text) ? text.replace(/^bearer\s+/i, "").trim() : text;
}

export async function resolveToken() {
  if (isMockMode()) return "mock-token";
  const fromHost = await window.QRStudioHost?.getToken?.();
  const hostToken = normalizeToken(fromHost);
  if (hostToken) return hostToken;
  if (authIdentity.token) return authIdentity.token;
  return normalizeToken(config.localBearerToken);
}

async function resolveCompanyId() {
  const fromHost = await window.QRStudioHost?.getCompanyId?.();
  if (fromHost != null && fromHost !== "") return String(fromHost);
  if (authIdentity.companyId) return authIdentity.companyId;
  if (config.companyId != null && config.companyId !== "") return String(config.companyId);
  return null;
}

async function resolveUserId() {
  const fromHost = await window.QRStudioHost?.getUserId?.();
  if (fromHost != null && fromHost !== "") return String(fromHost);
  if (authIdentity.userId) return authIdentity.userId;
  if (config.userId != null && config.userId !== "") return String(config.userId);
  return null;
}

async function request(method, path, options = {}) {
  const c = new AbortController();
  let timedOut = false;
  const t = setTimeout(() => {
    timedOut = true;
    c.abort();
  }, options.timeout || config.timeout);
  const onExternalAbort = () => c.abort();
  if (options.signal) {
    if (options.signal.aborted) c.abort();
    else options.signal.addEventListener("abort", onExternalAbort, { once: true });
  }
  const token = await resolveToken();
  const companyId = await resolveCompanyId();
  const userId = await resolveUserId();
  try {
    const q = qs(options.query);
    const r = await fetch(`${config.apiBaseUrl}${path}${q ? `?${q}` : ""}`, {
      method,
      signal: c.signal,
      credentials: "omit",
      headers: {
        "Content-Type": "application/json",
        ...(companyId ? { "X-Company-Id": companyId } : {}),
        ...(userId ? { "X-User-Id": userId } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(options.version ? { "If-Match": String(options.version) } : {}),
        ...(options.key ? { "Idempotency-Key": options.key } : {})
      },
      body: options.body ? JSON.stringify(options.body) : undefined
    });
    const data = r.status === 204 ? null : await r.json().catch(() => null);
    if (!r.ok) {
      throw new ApiError(data?.message || "请求失败", {
        status: r.status,
        code: data?.code,
        traceId: data?.traceId,
        fieldErrors: data?.fieldErrors
      });
    }
    return data;
  } catch (e) {
    if (e?.name === "AbortError") {
      if (timedOut && !options.signal?.aborted) {
        throw new ApiError("请求超时，请稍后重试", { code: "TIMEOUT", status: 0 });
      }
      throw e;
    }
    throw e;
  } finally {
    clearTimeout(t);
    options.signal?.removeEventListener?.("abort", onExternalAbort);
  }
}

const liveApi = {
  bootstrap: () => request("POST", "/auth/bootstrap", { timeout: 45000 }),
  me: () => request("GET", "/auth/me", { timeout: 45000 }),
  logout: () => request("POST", "/auth/logout"),
  context: q => request("GET", "/context", { query: q }),
  permissions: () => request("GET", "/me/permissions"),
  systems: () => request("GET", "/cube/systems", { timeout: 90000 }),
  forms: id => request("GET", `/cube/systems/${id}/forms`, { timeout: 90000 }),
  configuredSystems: () => request("GET", "/qr-configs/options/systems"),
  configuredForms: id => request("GET", `/qr-configs/options/systems/${id}/forms`),
  // formId=column_id；真实 CUBE 需带 systemId；流程表单优先传 definitionId
  fields: (id, systemId, definitionId) => request("GET", `/cube/forms/${id}/fields`, {
    query: {
      ...(systemId ? { systemId } : {}),
      ...(definitionId ? { definitionId } : {})
    },
    timeout: 90000
  }),
  records: (formId, body, signal) => request("POST", `/cube/forms/${formId}/records/query`, { body, signal }),
  list: (q, signal) => request("GET", "/qr-configs", { query: q, signal }),
  /** 列表页进入后复检当前页配置依赖；body.ids 为配置 ID 数组。 */
  revalidate: (ids, signal) => request("POST", "/qr-configs/revalidate", {
    body: { ids },
    signal,
    timeout: 90000
  }),
  stats: () => request("GET", "/qr-configs/stats"),
  validate: body => request("POST", "/qr-configs/validate", { body }),
  detail: id => request("GET", `/qr-configs/${id}`),
  create: b => request("POST", "/qr-configs", { body: b, key: newIdempotencyKey(), timeout: 60000 }),
  update: (id, b, v) => request("PUT", `/qr-configs/${id}`, { body: { ...b, version: v }, version: v, timeout: 60000 }),
  remove: (id, v) => request("DELETE", `/qr-configs/${id}`, { body: { version: v }, version: v }),
  enable: (id, on, v) => request("POST", `/qr-configs/${id}/${on ? "enable" : "disable"}`, { body: { version: v } }),
  preview: (id, b = {}, signal) => request("POST", `/qr-configs/${id}/preview`, { body: b, signal }),
  issueFieldCode: (id, recordId, signal) => request("POST", `/qr-configs/${id}/field-codes/issue`, { body: { recordId }, signal }),
  issueFieldCodes: (id, recordIds, signal) => request("POST", `/qr-configs/${id}/field-codes/issue-batch`, {
    body: { recordIds },
    signal,
    timeout: 60000
  }),
  previewBatch: (id, recordIds, signal) => request("POST", `/qr-configs/${id}/preview-batch`, { body: { recordIds }, signal }),
  qrCodeInstances: (id, q, signal) => request("GET", `/qr-configs/${id}/qr-codes`, { query: q, signal }),
  scanLogs: (id, q, signal) => request("GET", `/qr-configs/${id}/scan-logs`, { query: q, signal }),
  configLogs: (id, signal) => request("GET", `/qr-configs/${id}/config-logs`, { signal }),
  fieldsWithMeta: (formId, systemId, definitionId) => request("GET", `/cube/forms/${formId}/fields`, {
    query: {
      ...(systemId ? { systemId } : {}),
      ...(definitionId ? { definitionId } : {})
    },
    timeout: 90000
  })
};

function wrapMockError(fn) {
  return async (...args) => {
    try {
      return await fn(...args);
    } catch (e) {
      if (e instanceof ApiError) throw e;
      throw new ApiError(e?.message || "Mock 请求失败", {
        status: e?.status || 500,
        code: e?.code || "MOCK_ERROR"
      });
    }
  };
}

const mockedApi = Object.fromEntries(
  Object.entries(mockApi).map(([key, fn]) => [key, wrapMockError(fn.bind(mockApi))])
);

export const api = isMockMode() ? mockedApi : liveApi;

if (isMockMode() && typeof console !== "undefined") {
  console.info("[QRStudio] Mock 模式已开启：请求不会打真实后端。改 config.local.js 的 useMock: false 可恢复。");
}
