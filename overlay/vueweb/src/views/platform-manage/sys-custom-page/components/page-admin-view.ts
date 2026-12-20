import type { AssistAccess, AssistMode } from '@/service/api/page-admin';

/**
 * 平台后台 X5：「自定义页面」「平台模板」两页的纯函数（不引 vue，便于 tsx --test 单测）。
 */

export const PAGE_ADMIN_PAGES = [
  { routeKey: 'platform-manage_sys-custom-page', title: '自定义页面', localIcon: 'menu-cube-dynamic-system' },
  { routeKey: 'platform-manage_sys-templates', title: '平台模板', localIcon: 'menu-product-listing' },
] as const;

export const ASSIST_MODE_TEXT: Record<AssistMode, { label: string; hint: string }> = {
  all: { label: '全部开放', hint: '所有企业都能用页面助手（花费照样按套餐 f_page_assist 与 AI 点数余额扣）。' },
  plan: { label: '按套餐 + 名单', hint: '套餐含「页面助手」（f_page_assist）的企业，加上名单里的企业。' },
  list: { label: '只按名单', hint: '只有名单里的企业能用；名单为空 = 谁都不能用。' },
};

export interface ParsedIds {
  ids: number[];
  invalid: string[];
}

/** 名单输入框：逗号、顿号、空格、换行都能隔开；去重、排序；不是正整数的挑出来提示 */
export function parseCompanyIds(text: string, max = 500): ParsedIds {
  const seen = new Set<number>();
  const invalid: string[] = [];
  for (const raw of text.split(/[\s,，、;；]+/)) {
    const part = raw.trim();
    if (!part) continue;
    if (!/^[1-9]\d{0,17}$/.test(part)) {
      invalid.push(part);
      continue;
    }
    seen.add(Number(part));
  }
  const ids = [...seen].sort((a, b) => a - b).slice(0, max);
  return { ids, invalid };
}

export function formatCompanyIds(ids: number[]): string {
  return ids.join(', ');
}

/** 一句话说清当前范围 */
export function describeAccess(mode: AssistMode, ids: number[]): string {
  if (mode === 'all') return '全部企业';
  if (mode === 'plan') return ids.length ? `套餐含页面助手的企业 + 名单 ${ids.length} 家` : '套餐含页面助手的企业';
  return ids.length ? `只有名单里的 ${ids.length} 家：${ids.slice(0, 10).join('、')}${ids.length > 10 ? ' …' : ''}` : '名单为空，谁都不能用';
}

/** 改前改后对比（给二次确认框列出来）；没有变化回空数组 */
export function accessChanges(cur: Pick<AssistAccess, 'mode' | 'company_ids'>, next: { mode: AssistMode; ids: number[] }): string[] {
  const out: string[] = [];
  if (cur.mode !== next.mode) out.push(`开放方式：${ASSIST_MODE_TEXT[cur.mode].label} → ${ASSIST_MODE_TEXT[next.mode].label}`);
  const before = new Set(cur.company_ids);
  const after = new Set(next.ids);
  const added = next.ids.filter((id) => !before.has(id));
  const removed = cur.company_ids.filter((id) => !after.has(id));
  if (added.length) out.push(`名单新增：${added.join('、')}`);
  if (removed.length) out.push(`名单移除：${removed.join('、')}`);
  return out;
}

/** 有没有让后台进程没装的风险：.env 名单为空时服务器上没装页面助手后台进程（22-page-service.sh） */
export function workerRisk(access: Pick<AssistAccess, 'env_default'>, next: { mode: AssistMode; ids: number[] }): boolean {
  const envOpen = access.env_default.mode !== 'list' || access.env_default.company_ids.length > 0;
  const nextOpen = next.mode !== 'list' || next.ids.length > 0;
  return !envOpen && nextOpen;
}

export const TEMPLATE_STATUS_TEXT: Record<string, { label: string; type: 'info' | 'success' | 'warning' }> = {
  draft: { label: '草稿', type: 'info' },
  published: { label: '发布中', type: 'success' },
  offline: { label: '已下架', type: 'warning' },
};

export function bytesText(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

/** L2 原因：2–200 字 */
export function reasonError(reason: string): string {
  const n = [...reason.trim()].length;
  if (n < 2) return '请写明原因（至少 2 个字）';
  if (n > 200) return '原因最多 200 字';
  return '';
}
