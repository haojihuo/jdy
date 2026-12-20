import type { AiRuleTemplateItem, AiRuleTemplatesView } from '@/service/api/ai-rules';

/** 「从模板添加」弹窗的筛选和勾选，纯函数，方便测 */

export const ALL_GROUP = 'all';

export interface TemplateTab {
  key: string;
  label: string;
  count: number;
}

export function templateTabs(view: AiRuleTemplatesView): TemplateTab[] {
  const count = (key: string) => view.items.filter((t) => t.group === key).length;
  return [
    { key: ALL_GROUP, label: '全部', count: view.items.length },
    ...view.groups.map((g) => ({ ...g, count: count(g.key) })).filter((g) => g.count > 0),
  ];
}

/** 分类 + 关键词；多个词用空格隔开，要全都对上 */
export function filterTemplates(items: AiRuleTemplateItem[], group: string, keyword: string): AiRuleTemplateItem[] {
  const words = keyword.trim().toLowerCase().split(/\s+/).filter(Boolean);
  return items.filter((t) => {
    if (group !== ALL_GROUP && t.group !== group) return false;
    const text = `${t.title} ${t.content}`.toLowerCase();
    return words.every((w) => text.includes(w));
  });
}

/** 这一屏里还能勾的：已添加的不算 */
export function selectable(items: AiRuleTemplateItem[]): string[] {
  return items.filter((t) => !t.added).map((t) => t.code);
}

export function toggleCode(selected: ReadonlySet<string>, code: string): Set<string> {
  const next = new Set(selected);
  if (next.has(code)) next.delete(code);
  else next.add(code);
  return next;
}

/** 全选 / 取消全选这一屏，别的分类里已经勾的不动 */
export function toggleAll(selected: ReadonlySet<string>, codes: string[], on: boolean): Set<string> {
  const next = new Set(selected);
  codes.forEach((code) => (on ? next.add(code) : next.delete(code)));
  return next;
}

export const BATCH_MAX = 100;

/** 还能再加几条：受企业规则总数上限和一次最多 100 条两道限制 */
export function remainingSlots(limit: number, existing: number): number {
  return Math.max(0, Math.min(BATCH_MAX, limit - existing));
}
