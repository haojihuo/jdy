import type { PromptBuiltin, PromptSlotDetail, PromptSlotSummary, PromptVersion, PromptVersionStatus } from '@/service/api/ai-content';
import type { ReviewDiffItem } from '@/components/admin-review/review-model';

/** 平台后台 X4 提示词库页的纯函数（node 可测：prompt-view.test.ts） */

export const AI_CONTENT_PAGES = [
  { routeKey: 'platform-manage_sys-ai-prompts', title: 'AI 提示词库', localIcon: 'menu-system-manage' },
  { routeKey: 'platform-manage_sys-ai-patterns', title: 'AI 模式库', localIcon: 'menu-approval-flow' },
  { routeKey: 'platform-manage_sys-ai-experts', title: 'AI 行业专家', localIcon: 'menu-cube' },
] as const;

export function versionStatusMeta(s: PromptVersionStatus): { label: string; type: 'success' | 'warning' | 'info' | 'primary' } {
  switch (s) {
    case 'active':
      return { label: '全量生效', type: 'success' };
    case 'gray':
      return { label: '灰度中', type: 'warning' };
    case 'retired':
      return { label: '已停用', type: 'info' };
    default:
      return { label: '草稿', type: 'primary' };
  }
}

/** 一行文字说明槽位当前用的是什么 */
export function effectiveText(s: Pick<PromptSlotSummary, 'effective'>): string {
  const { full, gray } = s.effective;
  const base = full ? `全量 v${full.version}` : '内置版';
  return gray ? `${base}；灰度 v${gray.version}（${gray.company_ids?.length ?? 0} 家）` : base;
}

/** 企业 ID 输入：逗号 / 空格 / 换行分隔；返回去重排序后的正整数，或错误 */
export function parseCompanyIds(text: string): { ids: number[]; error: string | null } {
  const parts = text.split(/[\s,，、;；]+/).map(s => s.trim()).filter(Boolean);
  const ids = new Set<number>();
  for (const p of parts) {
    if (!/^\d{1,18}$/.test(p) || Number(p) <= 0) return { ids: [], error: `「${p}」不是有效的企业 ID` };
    ids.add(Number(p));
  }
  if (!ids.size) return { ids: [], error: '请至少填一个企业 ID' };
  if (ids.size > 200) return { ids: [], error: '灰度名单最多 200 家企业' };
  return { ids: [...ids].sort((a, b) => a - b), error: null };
}

/** 版本对比的可选项：内置版 + 各库版本 */
export interface CompareSide {
  key: string;
  label: string;
  system: string;
  user: string;
  model: string;
  use_reasoner: boolean;
  json_schema: unknown;
}

export function compareSides(detail: Pick<PromptSlotDetail, 'builtin' | 'versions'>): CompareSide[] {
  const b: PromptBuiltin = detail.builtin;
  const sides: CompareSide[] = [
    { key: 'builtin', label: '内置版', system: b.system, user: b.user, model: '默认', use_reasoner: false, json_schema: null },
  ];
  for (const v of detail.versions) {
    sides.push(versionSide(v, b));
  }
  return sides;
}

/** 库版本里留空的 system / user 沿用内置版（与生成侧一致） */
export function versionSide(v: PromptVersion, b: PromptBuiltin): CompareSide {
  return {
    key: `v${v.id}`,
    label: `v${v.version} ${v.name}（${versionStatusMeta(v.status).label}）`,
    system: v.system_prompt.trim() ? v.system_prompt : b.system,
    user: v.user_prompt_tpl && v.user_prompt_tpl.trim() ? v.user_prompt_tpl : b.user,
    model: v.model || '默认',
    use_reasoner: v.use_reasoner,
    json_schema: v.json_schema,
  };
}

export function compareItems(a: CompareSide, b: CompareSide): ReviewDiffItem[] {
  const items: ReviewDiffItem[] = [
    { key: 'system', label: '系统提示词', kind: 'text', before: a.system, after: b.system },
    { key: 'user', label: 'user 模板', kind: 'text', before: a.user, after: b.user },
    { key: 'model', label: '模型', kind: 'value', before: a.model, after: b.model },
    { key: 'reasoner', label: '推理档', kind: 'value', before: a.use_reasoner ? '开' : '关', after: b.use_reasoner ? '开' : '关' },
    { key: 'schema', label: '输出契约（json_schema）', kind: 'json', before: a.json_schema, after: b.json_schema },
  ];
  return items.filter(i => JSON.stringify(i.before ?? null) !== JSON.stringify(i.after ?? null));
}

/** 文本里用到的占位符；不在本阶段登记表里的单独列出（保存时后端会拒） */
export function placeholderCheck(text: string, allowed: string[]): { used: string[]; unknown: string[] } {
  const used = [...new Set([...text.matchAll(/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/g)].map(m => m[1]))];
  return { used, unknown: used.filter(k => !allowed.includes(k)) };
}

/** JSON 文本框 → 对象；空 = null */
export function parseJsonObject(text: string): { value: Record<string, unknown> | null; error: string | null } {
  if (!text.trim()) return { value: null, error: null };
  try {
    const v = JSON.parse(text);
    if (!v || typeof v !== 'object' || Array.isArray(v)) return { value: null, error: '必须是 JSON 对象' };
    return { value: v as Record<string, unknown>, error: null };
  } catch (e) {
    return { value: null, error: `JSON 格式不对：${(e as Error).message}` };
  }
}
