import type { OpsPermission, OpsPermissionTree, OpsScope, OpsStaff, SodConflict, StaffStatus } from '@/service/api/ops';

/**
 * 平台后台 Y1：「员工与角色」页的纯函数（不依赖 Vue / axios，node:test 可直接跑：npx tsx --test 本目录 staff-view.test.ts）。
 */
export const STAFF_PAGE = {
  key: 'sys-staff',
  routeKey: 'platform-manage_sys-staff',
  title: '员工与角色',
  localIcon: 'menu-admin-permission',
} as const;

type TagType = 'success' | 'info' | 'warning' | 'danger' | 'primary';

export function staffStatusMeta(s: Pick<OpsStaff, 'status' | 'active' | 'inactive_reason'>): { label: string; type: TagType } {
  if (s.status === 'left') return { label: '已离职', type: 'info' };
  if (s.status === 'disabled') return { label: '已停用', type: 'warning' };
  if (!s.active && s.inactive_reason === 'expired') return { label: '已过期', type: 'warning' };
  return s.active ? { label: '在职', type: 'success' } : { label: '不可用', type: 'warning' };
}

export const STATUS_OPTIONS: { value: StaffStatus | ''; label: string }[] = [
  { value: '', label: '全部' },
  { value: 'active', label: '在职' },
  { value: 'disabled', label: '已停用' },
  { value: 'left', label: '已离职' },
];

export function levelMeta(level: number): { label: string; type: TagType } {
  if (level >= 4) return { label: 'L4', type: 'danger' };
  if (level === 3) return { label: 'L3', type: 'danger' };
  if (level === 2) return { label: 'L2', type: 'warning' };
  return { label: 'L1', type: 'info' };
}

const MODULE_LABEL: Record<string, string> = { customer: '企业客户', partner: '合作伙伴', '*': '全部模块' };

/** 数据范围一句话：没登记 = 全部 */
export function scopeText(scopes: Record<string, OpsScope> | null | undefined): string {
  const entries = Object.entries(scopes ?? {});
  if (!entries.length) return '全部';
  return entries
    .map(([m, s]) => {
      const who = s.type === 'all' ? '全部' : `指定 ${s.ids.length} 个${s.type === 'companies' ? '客户' : '伙伴'}`;
      return `${MODULE_LABEL[m] ?? m}：${who}${s.expires_at ? `（至 ${s.expires_at.slice(0, 10)}）` : ''}`;
    })
    .join('；');
}

/** 权限点树按关键字筛（名称 / key）；空组去掉 */
export function filterTree(tree: OpsPermissionTree | null, kw: string): OpsPermissionTree['groups'] {
  if (!tree) return [];
  const k = kw.trim().toLowerCase();
  if (!k) return tree.groups;
  return tree.groups
    .map(g => ({ ...g, items: g.items.filter((p: OpsPermission) => p.name.toLowerCase().includes(k) || p.key.toLowerCase().includes(k)) }))
    .filter(g => g.items.length > 0);
}

/** 勾选状态：all / some / none（组级全选框用） */
export function groupState(items: OpsPermission[], picked: Set<string>): 'all' | 'some' | 'none' {
  const n = items.filter(p => picked.has(p.key)).length;
  if (n === 0) return 'none';
  return n === items.length ? 'all' : 'some';
}

export function toggleGroup(items: OpsPermission[], picked: Set<string>, on: boolean): Set<string> {
  const next = new Set(picked);
  for (const p of items) {
    if (on) next.add(p.key);
    else next.delete(p.key);
  }
  return next;
}

/** 两组权限点的差异（角色修改预览） */
export function permDiff(before: string[], after: string[]): { added: string[]; removed: string[] } {
  const b = new Set(before);
  const a = new Set(after);
  return { added: [...a].filter(k => !b.has(k)).sort(), removed: [...b].filter(k => !a.has(k)).sort() };
}

export function sodText(c: SodConflict): string {
  return `${c.level === 'block' ? '冲突（禁止）' : '提示'}：${c.name}（${c.left.join('、')} × ${c.right.join('、')}）`;
}

export function hasBlocking(conflicts: SodConflict[]): boolean {
  return conflicts.some(c => c.level === 'block');
}

/** 原因校验：强制授角色时必填 2–200 字 */
export function overrideReasonError(reason: string): string {
  const n = reason.trim().length;
  if (n < 2) return '请填写原因（至少 2 个字）';
  if (n > 200) return '原因最多 200 字';
  return '';
}

/** 只认 6 位数字 */
export function isTotpCode(v: string): boolean {
  return /^\d{6}$/.test(v.trim());
}
