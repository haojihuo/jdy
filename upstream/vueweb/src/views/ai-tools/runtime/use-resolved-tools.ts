import type { AiToolResolved } from '@/service/api/ai-tools';
import { resolveAiTools } from '@/service/api/ai-tools';

/**
 * 同一张表单里挂了 N 个工具，N 个字段各自去 resolve 会打 N 次请求。
 * 这里攒一拍（同一个宏任务内的请求合并），结果缓存 60 秒。
 */

const cache = new Map<string, { at: number; value: AiToolResolved }>();
const TTL = 60_000;

let pending: { refs: Map<string, { tool_id: number; version: number | null }>; promise: Promise<void> } | null = null;

function keyOf(toolId: number, version: number | null): string {
  return `${toolId}:${version ?? 0}`;
}

export async function resolveToolRef(toolId: number, version: number | null): Promise<AiToolResolved> {
  const key = keyOf(toolId, version);
  const hit = cache.get(key);
  if (hit && Date.now() - hit.at < TTL) return hit.value;

  if (!pending) {
    const refs = new Map<string, { tool_id: number; version: number | null }>();
    const promise = new Promise<void>((resolve) => setTimeout(resolve, 0)).then(async () => {
      const batch = pending;
      pending = null;
      if (!batch) return;
      const list = [...batch.refs.values()];
      try {
        const { resolved } = await resolveAiTools(list);
        resolved.forEach((item, i) => {
          const ref = list[i];
          if (ref) cache.set(keyOf(ref.tool_id, ref.version), { at: Date.now(), value: item });
        });
      } catch {
        // 失败不缓存，下次点击再试
      }
    });
    pending = { refs, promise };
  }
  pending.refs.set(key, { tool_id: toolId, version });
  await pending.promise;

  return (
    cache.get(key)?.value ?? {
      tool_id: toolId,
      available: false,
      reason: null,
      tool: null,
      version: null,
      definition: null,
    }
  );
}

export function invalidateResolvedTools(): void {
  cache.clear();
}
