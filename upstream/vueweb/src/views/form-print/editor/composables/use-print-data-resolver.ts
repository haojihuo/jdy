/**
 * 打印预览数据解析器：
 * - 成员/部门字段：org members / dept tree（字段值里是 iam id）
 * - 单据填写人 created_by：平台 user_id → platform-users profile（不要当 iam id 去查）
 */

import { type Ref, ref, watch } from 'vue';
import {
  type OrgDeptNodeDto,
  fetchOrgDeptTree,
  fetchOrgMembers,
  fetchPlatformUserDisplayName,
} from '@/views/form-print/service/org';
import { mapPool } from '@/views/form-print/service/batch-utils';
import type { PrintFieldDef } from '../utils/print-value-formatter';

export interface PrintDataResolverOptions {
  fields: Ref<PrintFieldDef[]>;
  instances: Ref<
    Array<{
      root_values?: Record<string, unknown>;
      subform_values?: Record<string, Record<string, unknown>[]>;
      meta?: { created_by?: number | null };
    }>
  >;
  /**
   * 是否远程解析成员/部门名。
   * 配置页演示假数据已带 name，应传 false，避免无意义请求与「正在解析」闪烁。
   */
  enabled?: Ref<boolean> | { readonly value: boolean };
}

export function usePrintDataResolver(options: PrintDataResolverOptions) {
  const memberNameMap = ref(new Map<string, string>());
  const deptNameMap = ref(new Map<number, string>());
  const resolving = ref(false);

  const MEMBER_TYPES = new Set(['member_picker', 'member_multi']);
  const DEPT_TYPES = new Set(['department_picker', 'department_multi']);

  function isEnabled(): boolean {
    return options.enabled ? options.enabled.value !== false : true;
  }

  function collectFieldCodes(types: Set<string>): string[] {
    return options.fields.value
      .filter((f) => types.has(f.type))
      .map((f) => f.code)
      .filter(Boolean);
  }

  /** 成员字段取值（iam id / {id,name}），不含 created_by */
  function collectMemberFieldIds(fieldCodes: string[]): Set<string> {
    const ids = new Set<string>();
    for (const inst of options.instances.value) {
      for (const code of fieldCodes) {
        const val = inst.root_values?.[code];
        if (val !== null && val !== undefined) extractIds(val, ids);
      }
      if (inst.subform_values) {
        for (const rows of Object.values(inst.subform_values)) {
          for (const row of rows) {
            for (const code of fieldCodes) {
              const val = row[code];
              if (val !== null && val !== undefined) extractIds(val, ids);
            }
          }
        }
      }
    }
    return ids;
  }

  function collectCreatedByPlatformUserIds(): number[] {
    const ids = new Set<number>();
    for (const inst of options.instances.value) {
      const n = Number(inst.meta?.created_by);
      if (Number.isFinite(n) && n > 0) ids.add(n);
    }
    return [...ids];
  }

  function extractIds(val: unknown, ids: Set<string>): void {
    if (val && typeof val === 'object' && !Array.isArray(val)) {
      const obj = val as Record<string, unknown>;
      // 成员字段运行态：优先 iam id（obj.id）
      const id = String(obj.id ?? '').trim();
      if (id) ids.add(id);
      return;
    }
    if (typeof val === 'string') {
      for (const part of val.split(',')) {
        const trimmed = part.trim();
        if (trimmed) ids.add(trimmed);
      }
    } else if (typeof val === 'number') {
      ids.add(String(val));
    } else if (Array.isArray(val)) {
      for (const item of val) extractIds(item, ids);
    }
  }

  async function resolveMemberFields(): Promise<Map<string, string>> {
    const codes = collectFieldCodes(MEMBER_TYPES);
    const neededIds = collectMemberFieldIds(codes);
    const map = new Map<string, string>();
    if (!neededIds.size) return map;

    let page = 1;
    const pageSize = 100;
    const maxPages = 50;
    let hasMore = true;

    while (hasMore && page <= maxPages) {
      try {
        const result = await fetchOrgMembers(page, pageSize);
        for (const m of result.items) {
          if (!m.display_name) continue;
          // 成员字段存 iam id
          map.set(String(m.id), m.display_name);
        }
        hasMore = result.items.length >= pageSize;
        page += 1;
        if ([...neededIds].every((id) => map.has(id))) break;
      } catch (e) {
        console.warn('[PrintDataResolver] Failed to fetch members:', e);
        break;
      }
    }
    return map;
  }

  /** 填写人：平台 user_id → display_name */
  async function resolveCreatedByNames(): Promise<Map<string, string>> {
    const map = new Map<string, string>();
    const userIds = collectCreatedByPlatformUserIds();
    if (!userIds.length) return map;

    await mapPool(userIds, 5, async (userId) => {
      const name = await fetchPlatformUserDisplayName(userId);
      if (name) map.set(String(userId), name);
    });
    return map;
  }

  async function resolveDepts(): Promise<void> {
    const codes = collectFieldCodes(DEPT_TYPES);
    if (!codes.length) return;

    try {
      const tree = await fetchOrgDeptTree();
      const map = new Map<number, string>();
      flattenDeptTree(tree, map);
      deptNameMap.value = map;
    } catch (e) {
      console.warn('[PrintDataResolver] Failed to fetch dept tree:', e);
    }
  }

  function flattenDeptTree(nodes: OrgDeptNodeDto[], map: Map<number, string>): void {
    for (const node of nodes) {
      map.set(node.id, node.name);
      if (node.children?.length) flattenDeptTree(node.children, map);
    }
  }

  async function resolve(): Promise<void> {
    if (!isEnabled() || !options.instances.value.length) {
      resolving.value = false;
      return;
    }
    resolving.value = true;
    try {
      const [memberMap, createdByMap] = await Promise.all([
        resolveMemberFields(),
        resolveCreatedByNames(),
        resolveDepts(),
      ]);
      const merged = new Map<string, string>([...memberMap, ...createdByMap]);
      memberNameMap.value = merged;
    } finally {
      resolving.value = false;
    }
  }

  watch(
    () => ({
      enabled: isEnabled(),
      instLen: options.instances.value.length,
      fieldLen: options.fields.value.length,
      createdKeys: options.instances.value.map((i) => i.meta?.created_by ?? '').join(','),
    }),
    () => {
      if (!isEnabled()) {
        resolving.value = false;
        return;
      }
      if (options.instances.value.length > 0) void resolve();
    },
    { immediate: true },
  );

  return { memberNameMap, deptNameMap, resolving };
}
