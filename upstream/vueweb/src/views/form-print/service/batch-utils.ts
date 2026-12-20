import type { TemplateData } from '@/views/form-print/editor/types';

/** 校验打印模板画布结构，避免 as 强转后预览期才崩溃 */
export function assertTemplateData(data: unknown): TemplateData {
  if (!data || typeof data !== 'object') {
    throw new Error('打印模板数据结构不完整');
  }
  const d = data as Record<string, unknown>;
  if (!Array.isArray(d.cells)) {
    throw new TypeError('打印模板缺少 cells');
  }
  return data as TemplateData;
}

export async function mapPool<T, R>(
  items: T[],
  limit: number,
  mapper: (item: T, index: number) => Promise<R>,
): Promise<R[]> {
  const results = Array.from({ length: items.length });
  let next = 0;
  const workers = Array.from({ length: Math.min(Math.max(1, limit), items.length) }, async () => {
    while (next < items.length) {
      const i = next++;
      results[i] = await mapper(items[i]!, i);
    }
  });
  await Promise.all(workers);
  return results;
}
