/**
 * 原型模式（ai-locked）：第 3 批「设计级原型」是纯前端静态站，没有 /api。
 * ProtoBuilder 会往 src/proto/manifest.ts 写一份清单（系统 / 菜单 / 角色 / 假人员 / 假部门）；
 * 这个文件在就是原型模式：/api/me 换成按「当前角色」拼出来的身份，角色可以被父页 postMessage(hs:role) 切换，
 * 也可以用 ?role=key 打开（截图工具用）。正式构建里没有 manifest.ts，import.meta.glob 为空，一切照旧。
 */
import type { DeptNode, Me, PlatformUser } from './api';

export interface ProtoRole {
  key: string;
  name: string;
  level: 'super_admin' | 'admin' | 'employee';
  data_scope: 'self' | 'dept' | 'all';
  permissions: string[];
  user_name?: string;
  dept_name?: string;
}

export interface ProtoManifest {
  system: { name: string; slug: string };
  menus: Me['menus'];
  roles: ProtoRole[];
  users?: PlatformUser[];
  depts?: DeptNode[];
}

const mods = import.meta.glob('../proto/manifest.ts', { eager: true }) as Record<string, { manifest?: ProtoManifest }>;
export const protoManifest: ProtoManifest | null = Object.values(mods)[0]?.manifest ?? null;
export const isProto = protoManifest !== null;

const STORAGE_KEY = 'hs-proto-role';
let currentKey: string | null = null;

function initialKey(): string | null {
  if (typeof window === 'undefined') return null;
  const q = new URLSearchParams(window.location.search).get('role');
  if (q) return q;
  try {
    return window.sessionStorage.getItem(STORAGE_KEY);
  } catch {
    return null;
  }
}

export function protoRole(): ProtoRole | null {
  if (!protoManifest || protoManifest.roles.length === 0) return null;
  if (currentKey === null) currentKey = initialKey();
  return protoManifest.roles.find((r) => r.key === currentKey) ?? protoManifest.roles[0];
}

export function setProtoRole(key: string): boolean {
  if (!protoManifest) return false;
  if (!protoManifest.roles.some((r) => r.key === key)) return false;
  currentKey = key;
  try {
    window.sessionStorage.setItem(STORAGE_KEY, key);
  } catch {
    /* 隐私模式 */
  }
  return true;
}

/** 按当前角色拼 /api/me 的返回：权限 = 角色权限 → 数据范围；菜单按权限过滤 */
export function protoMe(): Me {
  const m = protoManifest as ProtoManifest;
  const role = protoRole() as ProtoRole;
  const permissions: Me['permissions'] = {};
  for (const p of role.permissions) permissions[p] = role.data_scope;
  const menus = m.menus.filter((menu) => !menu.permission || menu.permission.split('|').some((p) => p in permissions));
  const dept = (m.depts ?? []).find((d) => d.name === role.dept_name) ?? (m.depts ?? [])[0];
  return {
    user: {
      user_id: 100 + m.roles.indexOf(role),
      company_id: 1,
      name: role.user_name ?? role.name,
      level: role.level,
      dept_ids: dept ? [dept.id] : [],
      primary_dept_id: dept?.id ?? null,
    },
    permissions,
    system: { name: m.system.name, slug: m.system.slug, base_path: '' },
    menus,
  };
}

export function protoUsers(q: { keyword?: string; dept_id?: number; ids?: number[]; limit?: number }): PlatformUser[] {
  let list = protoManifest?.users ?? [];
  if (q.keyword) list = list.filter((u) => u.display_name.includes(q.keyword as string));
  if (q.dept_id) list = list.filter((u) => u.dept_ids.includes(q.dept_id as number));
  if (q.ids?.length) list = list.filter((u) => (q.ids as number[]).includes(u.user_id));
  return list.slice(0, q.limit ?? 50);
}

export function protoDepts(): DeptNode[] {
  return protoManifest?.depts ?? [];
}
