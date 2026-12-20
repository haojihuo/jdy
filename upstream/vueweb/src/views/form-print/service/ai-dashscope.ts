/**
 * 阿里云 DashScope（OpenAI 兼容模式）客户端。
 *
 * 安全约定：
 * - 生产构建禁止读取 VITE_DASHSCOPE_API_KEY（会打进浏览器包）。
 * - 本地开发可用 .env*.local 的 VITE_DASHSCOPE_*；或运行时 sessionStorage 临时填入。
 * - 正式环境应改为后端代理，前端不持有 sk。
 */

const PROXY_BASE = '/dashscope-api/compatible-mode/v1';
const RUNTIME_KEY_STORAGE = 'print-dashscope-api-key';

export function getDashScopeApiKey(): string {
  // 生产绝不使用打包进前端的 VITE_ 密钥
  if (import.meta.env.PROD) {
    try {
      return String(sessionStorage.getItem(RUNTIME_KEY_STORAGE) || '').trim();
    } catch {
      return '';
    }
  }
  const fromEnv = String(import.meta.env.VITE_DASHSCOPE_API_KEY || '').trim();
  if (fromEnv) return fromEnv;
  try {
    return String(sessionStorage.getItem(RUNTIME_KEY_STORAGE) || '').trim();
  } catch {
    return '';
  }
}

/** 仅开发联调：把 key 放进 sessionStorage，不写入源码/不进 git */
export function setDashScopeRuntimeApiKey(key: string): void {
  try {
    const v = String(key || '').trim();
    if (v) sessionStorage.setItem(RUNTIME_KEY_STORAGE, v);
    else sessionStorage.removeItem(RUNTIME_KEY_STORAGE);
  } catch {
    /* ignore */
  }
}

export function getDashScopeModel(): string {
  const m = String(import.meta.env.VITE_DASHSCOPE_MODEL || 'qwen-plus').trim();
  return m || 'qwen-plus';
}

export function isDashScopeConfigured(): boolean {
  return getDashScopeApiKey().length > 0;
}

export interface DashScopeChatMessage {
  role: 'system' | 'user' | 'assistant';
  content: string;
}

function authHeaders(): HeadersInit {
  const key = getDashScopeApiKey();
  if (!key) {
    throw new Error(
      import.meta.env.PROD
        ? '生产环境未配置 AI 密钥：请由后端代理 DashScope，或临时在会话中设置（不推荐）'
        : 'AI 服务未配置，请联系管理员',
    );
  }
  return {
    Authorization: `Bearer ${key}`,
    'Content-Type': 'application/json',
  };
}

/** 非流式 chat，返回 assistant 文本 */
export async function dashscopeChat(
  messages: DashScopeChatMessage[],
  opts?: { signal?: AbortSignal; temperature?: number },
): Promise<string> {
  const resp = await fetch(`${PROXY_BASE}/chat/completions`, {
    method: 'POST',
    headers: authHeaders(),
    signal: opts?.signal,
    body: JSON.stringify({
      model: getDashScopeModel(),
      messages,
      temperature: opts?.temperature ?? 0.3,
      stream: false,
    }),
  });
  if (!resp.ok) {
    const text = await resp.text().catch(() => '');
    throw new Error(`DashScope HTTP ${resp.status}: ${text || resp.statusText}`);
  }
  const json = await resp.json();
  const content = json?.choices?.[0]?.message?.content;
  if (typeof content !== 'string' || !content.trim()) {
    throw new Error('DashScope 未返回有效内容');
  }
  return content;
}

/** 流式 chat；onDelta 每次追加文本，最终返回全文 */
export async function dashscopeChatStream(
  messages: DashScopeChatMessage[],
  onDelta: (chunk: string, full: string) => void,
  opts?: { signal?: AbortSignal; temperature?: number },
): Promise<string> {
  const resp = await fetch(`${PROXY_BASE}/chat/completions`, {
    method: 'POST',
    headers: authHeaders(),
    signal: opts?.signal,
    body: JSON.stringify({
      model: getDashScopeModel(),
      messages,
      temperature: opts?.temperature ?? 0.4,
      stream: true,
    }),
  });
  if (!resp.ok) {
    const text = await resp.text().catch(() => '');
    throw new Error(`DashScope HTTP ${resp.status}: ${text || resp.statusText}`);
  }
  const reader = resp.body?.getReader();
  if (!reader) throw new Error('无法读取 DashScope 响应流');

  const decoder = new TextDecoder();
  let buffer = '';
  let full = '';

  while (true) {
    const { done, value } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });
    const lines = buffer.split('\n');
    buffer = lines.pop() ?? '';
    for (const line of lines) {
      const trimmed = line.trim();
      if (!trimmed.startsWith('data:')) continue;
      const payload = trimmed.slice(5).trim();
      if (payload === '[DONE]') continue;
      try {
        const obj = JSON.parse(payload);
        const delta = obj?.choices?.[0]?.delta?.content;
        if (typeof delta === 'string' && delta) {
          full += delta;
          onDelta(delta, full);
        }
      } catch {
        // skip malformed chunk
      }
    }
  }
  if (!full.trim()) throw new Error('DashScope 流式响应为空');
  return full;
}

/** 从模型输出中提取 JSON 对象（支持 ```json 围栏） */
export function extractJsonObject(text: string): Record<string, unknown> | null {
  const fence = /```json\s*\n([\s\S]*?)\n\s*```/i.exec(text);
  const raw = fence?.[1] ?? text;
  const start = raw.indexOf('{');
  const end = raw.lastIndexOf('}');
  if (start < 0 || end <= start) return null;
  try {
    return JSON.parse(raw.slice(start, end + 1)) as Record<string, unknown>;
  } catch {
    return null;
  }
}
