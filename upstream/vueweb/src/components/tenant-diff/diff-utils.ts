import type { Component } from 'vue';
import {
  Collection,
  Connection,
  Document,
  EditPen,
  Files,
  Folder,
  Monitor,
  Printer,
  Share,
  View,
} from '@element-plus/icons-vue';
import type { DiffData, DiffNode, DiffOp, ObjectType } from './types';

/**
 * 差异视图共用的常量与树工具（从 G 的 delegation-review/modules/review-utils.ts 复制抽取，MZ11；G 的页面不改）。
 */

export const TYPE_META: Record<string, { label: string; icon: Component }> = {
  system: { label: '系统', icon: Monitor },
  column: { label: '栏目', icon: Folder },
  form: { label: '表单', icon: Document },
  field: { label: '字段', icon: EditPen },
  approval: { label: '审批', icon: Connection },
  print: { label: '打印', icon: Printer },
  page: { label: '页面', icon: Files },
  dataflow: { label: '数据流', icon: Share },
  publish_scope: { label: '发布范围', icon: View },
};

/** 后端多给了未知类型也不白屏 */
export function typeMeta(type: string | undefined) {
  return TYPE_META[String(type)] ?? { label: type || '对象', icon: Collection };
}

/** 新增绿 / 修改橙 / 删除红 */
export const OP_META: Record<DiffOp, { label: string; short: string; tag: 'success' | 'warning' | 'danger' | 'info' }> = {
  added: { label: '新增', short: '增', tag: 'success' },
  modified: { label: '修改', short: '改', tag: 'warning' },
  removed: { label: '删除', short: '删', tag: 'danger' },
  unchanged: { label: '未变', short: '—', tag: 'info' },
};

export function opMeta(op: string | undefined) {
  return OP_META[op as DiffOp] ?? OP_META.unchanged;
}

/** 属性值转成可读文本：对象 / 数组用缩进 JSON，空值显示「（空）」 */
export function formatValue(v: unknown): string {
  if (v === undefined || v === null || v === '') return '（空）';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (typeof v === 'object') {
    try {
      return JSON.stringify(v, null, 2);
    } catch {
      return String(v);
    }
  }
  return String(v);
}

export function walk(nodes: DiffNode[] | undefined, fn: (n: DiffNode, parents: DiffNode[]) => void, parents: DiffNode[] = []) {
  (nodes ?? []).forEach((n) => {
    fn(n, parents);
    walk(n.children, fn, [...parents, n]);
  });
}

export function findNode(nodes: DiffNode[] | undefined, key: string): DiffNode | null {
  for (const n of nodes ?? []) {
    if (n.key === key) return n;
    const hit = findNode(n.children, key);
    if (hit) return hit;
  }
  return null;
}

export function findFirst(nodes: DiffNode[] | undefined, pred: (n: DiffNode) => boolean): DiffNode | null {
  for (const n of nodes ?? []) {
    if (pred(n)) return n;
    const hit = findFirst(n.children, pred);
    if (hit) return hit;
  }
  return null;
}

export function isChanged(n: DiffNode) {
  return n.op !== 'unchanged' || Boolean(n.type_change);
}

/** 命中节点 + 通往它的路径保留（只看变化时父节点不能丢，否则子节点没有上下文） */
export function filterTree(nodes: DiffNode[] | undefined, onlyChanged: boolean, type: ObjectType | 'all'): DiffNode[] {
  if (!onlyChanged && type === 'all') return nodes ?? [];
  const out: DiffNode[] = [];
  (nodes ?? []).forEach((n) => {
    const kids = filterTree(n.children, onlyChanged, type);
    const hit = (type === 'all' || n.type === type) && (!onlyChanged || isChanged(n));
    if (hit || kids.length) out.push({ ...n, children: kids });
  });
  return out;
}

export function countByType(diff: DiffData | null | undefined): Record<string, number> {
  const res: Record<string, number> = {};
  const byType = diff?.summary?.by_type;
  if (byType) {
    Object.keys(byType).forEach((t) => {
      const c = byType[t];
      if (c) res[t] = (c.added ?? 0) + (c.modified ?? 0) + (c.removed ?? 0);
    });
    return res;
  }
  walk(diff?.tree, (n) => {
    if (n.op !== 'unchanged') res[n.type] = (res[n.type] ?? 0) + 1;
  });
  return res;
}

/** 整棵树的增删改合计（没给 summary 时自己数） */
export function totals(diff: DiffData | null | undefined) {
  if (diff?.summary) return { added: diff.summary.added ?? 0, modified: diff.summary.modified ?? 0, removed: diff.summary.removed ?? 0 };
  const s = { added: 0, modified: 0, removed: 0 };
  walk(diff?.tree, (n) => {
    if (n.op === 'added') s.added += 1;
    else if (n.op === 'modified') s.modified += 1;
    else if (n.op === 'removed') s.removed += 1;
  });
  return s;
}
