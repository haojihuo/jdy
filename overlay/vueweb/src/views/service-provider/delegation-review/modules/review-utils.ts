import type { Component } from 'vue';
import { ElMessage } from 'element-plus';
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
import { PartnerApiError, partnerErrorText } from '@/service/api/partner-sandbox';

/**
 * 差异审核页共用的常量与小工具。
 * 放在 modules 下（elegant-router 只把 index.vue 当路由），各子组件都从这里取，保证颜色 / 文案一致。
 */

type ObjectType = Api.PartnerSandbox.ObjectType;
type DiffOp = Api.PartnerSandbox.DiffOp;
type DiffNode = Api.PartnerSandbox.DiffNode;

export const TYPE_META: Record<ObjectType, { label: string; icon: Component }> = {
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
  return TYPE_META[type as ObjectType] ?? { label: type || '对象', icon: Collection };
}

/** 新增绿 / 修改橙 / 删除红（P5 §9.4 审核页约定） */
export const OP_META: Record<DiffOp, { label: string; short: string; tag: 'success' | 'warning' | 'danger' | 'info' }> = {
  added: { label: '新增', short: '增', tag: 'success' },
  modified: { label: '修改', short: '改', tag: 'warning' },
  removed: { label: '删除', short: '删', tag: 'danger' },
  unchanged: { label: '未变', short: '—', tag: 'info' },
};

export function opMeta(op: string | undefined) {
  return OP_META[op as DiffOp] ?? OP_META.unchanged;
}

export const SANDBOX_STATE_META: Record<
  Api.PartnerSandbox.SandboxState,
  { label: string; tag: 'success' | 'warning' | 'danger' | 'info' | 'primary' }
> = {
  CREATING: { label: '沙箱创建中', tag: 'primary' },
  READY: { label: '沙箱就绪', tag: 'success' },
  FAILED: { label: '沙箱异常', tag: 'danger' },
  PUBLISHING: { label: '发布中', tag: 'warning' },
  PUBLISHED: { label: '已发布', tag: 'success' },
  ROLLED_BACK: { label: '已回滚', tag: 'info' },
  DESTROYED: { label: '已销毁', tag: 'info' },
};

export const PUBLISH_STATUS_META: Record<
  Api.PartnerSandbox.PublishRecord['status'],
  { label: string; tag: 'success' | 'warning' | 'danger' | 'info' | 'primary' }
> = {
  PUBLISHING: { label: '发布中', tag: 'primary' },
  PUBLISHED: { label: '已发布', tag: 'success' },
  PUBLISH_FAILED: { label: '发布失败', tag: 'danger' },
  ROLLING_BACK: { label: '回滚中', tag: 'warning' },
  ROLLED_BACK: { label: '已回滚', tag: 'info' },
  ROLLBACK_INCOMPLETE: { label: '回滚不完整', tag: 'danger' },
};

export const TASK_STATUS_META: Record<
  Api.PartnerSandbox.TaskBrief['status'],
  { label: string; progress: '' | 'success' | 'exception' | 'warning' }
> = {
  PENDING: { label: '排队中', progress: '' },
  RUNNING: { label: '执行中', progress: '' },
  SUCCEEDED: { label: '已完成', progress: 'success' },
  FAILED: { label: '失败', progress: 'exception' },
  COMPENSATED: { label: '失败，已自动撤回', progress: 'warning' },
  COMPENSATE_INCOMPLETE: { label: '失败，撤回不完整', progress: 'exception' },
};

export function isTaskRunning(status: string | undefined) {
  return status === 'PENDING' || status === 'RUNNING';
}

/** 后端时间可能是 ISO 串或「Y-m-d H:i:s」，只做轻量格式化，不引入日期库 */
export function formatTime(v: string | null | undefined) {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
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

// ---------------- 树工具 ----------------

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

/** 深度优先找第一个满足条件的节点 */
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

/**
 * 按「只看有变化 / 对象类型」过滤：命中的节点保留，没命中但子孙里有命中的作为路径保留（否则子节点会失去上下文）。
 * 返回新数组，不改原树。
 */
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

/** 每种类型的变化数量；后端给了 summary.by_type 就用后端的，没给就自己数 */
export function countByType(review: Api.PartnerSandbox.Review | null): Partial<Record<ObjectType, number>> {
  const res: Partial<Record<ObjectType, number>> = {};
  const byType = review?.summary?.by_type;
  if (byType) {
    (Object.keys(byType) as ObjectType[]).forEach((t) => {
      const c = byType[t];
      if (c) res[t] = (c.added ?? 0) + (c.modified ?? 0) + (c.removed ?? 0);
    });
    return res;
  }
  walk(review?.tree, (n) => {
    if (n.op !== 'unchanged') res[n.type] = (res[n.type] ?? 0) + 1;
  });
  return res;
}

// ---------------- 错误处理 ----------------

/**
 * 统一处理 partner-service 错误。共享的 usePartnerError（J 包）还没交付，这里就地处理：
 *  - FEATURE_DISABLED：返回 'feature_disabled'，由页面切到「沙箱功能未开放」空状态，不弹提示
 *  - STATE_CONFLICT：提示当前状态，方便审核人知道为什么点不动（如委托已被终止、已经发布过）
 *  - 其他：直接弹后端 message
 */
export function handlePartnerError(e: unknown, fallback?: string): 'feature_disabled' | 'handled' {
  if (e instanceof PartnerApiError) {
    if (e.code === 'FEATURE_DISABLED') return 'feature_disabled';
    if (e.code === 'STATE_CONFLICT') {
      const state = (e.data as { state?: string } | null)?.state;
      ElMessage.warning(state ? `当前状态（${state}）不允许此操作` : e.message || '当前状态不允许此操作');
      return 'handled';
    }
  }
  ElMessage.error(partnerErrorText(e, fallback));
  return 'handled';
}
