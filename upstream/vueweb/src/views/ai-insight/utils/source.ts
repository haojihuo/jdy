import type { AiInsightSource } from '@/service/api/ai-insight';

/** 工具名 → 人话 */
export const TOOL_LABELS: Record<string, string> = {
  aggregate: '统计',
  query_rows: '查明细',
  compare_periods: '对比',
  describe_form: '看表结构',
  list_forms: '找表',
  distinct_values: '看取值',
};

export function toolLabel(tool: string | undefined): string {
  return (tool && TOOL_LABELS[tool]) || tool || '查询';
}

/** 一步口径的要点列表：表 / 时间 / 范围 / 筛选 / 草稿 / 分组 */
export function sourceParts(src: AiInsightSource | undefined): string[] {
  if (!src) return [];
  const parts: string[] = [];
  if (src.form) parts.push(`「${src.form}」`);
  if (src.time) parts.push(src.time);
  if (src.group_by?.length) parts.push(`按 ${src.group_by.join(' / ')} 分组`);
  if (src.filters?.length) parts.push(...src.filters);
  if (src.scope && src.scope !== '全部数据') parts.push(`范围：${src.scope}`);
  if (src.drafts_included) parts.push(`含 ${src.drafts_included} 条草稿`);
  return parts;
}

/** 悬停提示用的一行话：第 N 步 · 统计「生产日报」 · 2026-10-30 · 按产线分组 */
export function describeSource(step: number, src: AiInsightSource | undefined): string {
  const head = `第 ${step} 步 · ${toolLabel(src?.tool)}`;
  const parts = sourceParts(src);
  return parts.length ? `${head} ${parts.join(' · ')}` : head;
}
