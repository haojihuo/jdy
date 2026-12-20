import type { AiSettingChanges, AiSettingItem } from '@/service/api/ai-content';

/** 平台后台 Y4：AI 额度与限流页、小工具模板页的路由清单与纯函数（node 可测：quota-model.test.ts） */

export const AI_QUOTA_TOOLS_PAGES = [
  { routeKey: 'platform-manage_sys-ai-quota', title: 'AI 额度与限流', localIcon: 'menu-system-manage' },
  { routeKey: 'platform-manage_sys-ai-tools', title: 'AI 小工具模板', localIcon: 'menu-cube' },
] as const;

/** 页面上每一项的编辑状态：draft = 输入框里的值；reset = 点了「恢复默认」 */
export interface SettingDraft {
  draft: number | null | undefined;
  reset: boolean;
}

/** 前端先按登记的类型与上下限校验一遍（后端会再校验），返回错误文字或 null */
export function checkSettingValue(item: Pick<AiSettingItem, 'type' | 'min' | 'max' | 'allow_zero'>, value: unknown): string | null {
  if (value === null || value === undefined || value === '' || typeof value === 'boolean') return '必须是数字';
  const n = typeof value === 'number' ? value : Number(value);
  if (!Number.isFinite(n)) return '必须是数字';
  if (item.type === 'int' && !Number.isInteger(n)) return '必须是整数';
  if (item.allow_zero && n === 0) return null;
  if (n < item.min || n > item.max) return `超出允许范围 ${item.min} ~ ${item.max}${item.allow_zero ? '（或 0 = 不限）' : ''}`;
  return null;
}

/** 汇总要提交的改动：只收与当前生效值不同的项；「恢复默认」且当前有库值的提交 null */
export function collectChanges(items: AiSettingItem[], drafts: Record<string, SettingDraft | undefined>): { changes: AiSettingChanges; errors: Record<string, string> } {
  const changes: AiSettingChanges = {};
  const errors: Record<string, string> = {};
  for (const item of items) {
    const d = drafts[item.key];
    if (!d) continue;
    if (d.reset) {
      if (item.overridden || item.invalid_row) changes[item.key] = null;
      continue;
    }
    if (d.draft === undefined || d.draft === item.effective) continue;
    const err = checkSettingValue(item, d.draft);
    if (err) {
      errors[item.key] = err;
      continue;
    }
    changes[item.key] = d.draft as number;
  }
  return { changes, errors };
}

/** 显示用：0 且允许 0 → 「不限」，否则 值 + 单位 */
export function formatSetting(item: Pick<AiSettingItem, 'allow_zero' | 'unit'>, v: number | null | undefined): string {
  if (v === null || v === undefined) return '—';
  if (item.allow_zero && v === 0) return '不限';
  return item.unit ? `${v} ${item.unit}` : String(v);
}

/** 关键词 / 字段类型输入框：逗号、顿号、空白分隔，去空去重 */
export function splitList(text: string): string[] {
  return [...new Set(text.split(/[,，、\s]+/u).map(s => s.trim()).filter(Boolean))];
}

/** 模板定义 JSON 文本 → 对象；不是对象返回错误 */
export function parseDefinition(text: string): { value: Record<string, unknown> | null; error: string | null } {
  try {
    const v = JSON.parse(text);
    if (!v || typeof v !== 'object' || Array.isArray(v)) return { value: null, error: '定义必须是 JSON 对象' };
    return { value: v as Record<string, unknown>, error: null };
  } catch (e) {
    return { value: null, error: `JSON 格式错误：${(e as Error).message}` };
  }
}

export const TEMPLATE_ACTION_LABELS: Record<string, string> = {
  seed: '内置种子',
  create: '新增',
  revise: '改版',
  retire: '下架',
  restore: '重新上架',
  reset_builtin: '恢复内置',
};
