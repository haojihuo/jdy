import type { ConfigChange, ConfigChangeKey, ConfigChangeStatus } from '@/service/api/config-changes';

/**
 * 平台后台 Y5：配置变更单页面的纯函数（node 里可单测，不依赖组件库）。
 */

export const CHANGES_PAGE = {
  key: 'sys-changes',
  routeKey: 'platform-manage_sys-changes',
  title: '配置变更单',
  localIcon: 'menu-enterprise-audit',
} as const;

export const STATUS_META: Record<ConfigChangeStatus, { label: string; type: 'warning' | 'success' | 'danger' | 'info' | 'primary' }> = {
  pending: { label: '待复核', type: 'warning' },
  approved: { label: '待执行', type: 'primary' },
  running: { label: '执行中', type: 'primary' },
  succeeded: { label: '已生效', type: 'success' },
  failed: { label: '失败（已恢复）', type: 'danger' },
  rejected: { label: '已拒绝', type: 'info' },
  withdrawn: { label: '已撤回', type: 'info' },
  expired: { label: '已作废', type: 'info' },
};

/** 执行器的结果码 → 中文（37-config-executor.sh 写的固定码） */
export const EXEC_RESULT_TEXT: Record<string, string> = {
  ok: '已写入并重跑脚本，健康检查通过',
  running: '执行中',
  failed_restored: '脚本失败，已恢复原值并重跑',
  failed_restore_failed: '脚本失败，恢复后仍不正常，需人工处理',
  unhealthy_restored: '健康检查不过，已恢复原值并重跑',
  unhealthy_restore_failed: '健康检查不过，恢复后仍不正常，需人工处理',
  interrupted: '执行中断（未改动配置）',
  interrupted_restored: '执行中断，已恢复原值',
  interrupted_restore_failed: '执行中断，恢复失败，需人工处理',
  interrupted_unknown: '执行中断，需人工核对',
  rejected_invalid: '执行器校验不通过，未执行',
  backup_failed: '备份失败，未执行',
  write_failed: '写入失败，已恢复',
  expired: '批准后超时未执行，已作废',
};

export function statusMeta(s: string): { label: string; type: 'warning' | 'success' | 'danger' | 'info' | 'primary' } {
  const m = STATUS_META[s as ConfigChangeStatus];
  if (m) {
    return s === 'failed' ? { ...m, label: '失败' } : m;
  }
  return { label: s || '未知', type: 'info' };
}

export function execText(c: Pick<ConfigChange, 'exec'>): string {
  const r = c.exec?.result;
  if (!r) return '';
  return EXEC_RESULT_TEXT[r] ?? r;
}

/** 当前值：快照不新鲜 / 值不可见 → 「未知」；没设置 → 「未设置（用默认值）」 */
export function currentText(k: Pick<ConfigChangeKey, 'current'>): string {
  const c = k.current;
  if (!c || c.state === 'UNKNOWN') return '未知';
  if (c.state === 'MISSING') return '未设置（脚本默认值）';
  if (c.state === 'EMPTY') return '空';
  return c.value ?? '未知';
}

/** 可选的新值：去掉当前值（当前值未知时全部可选，复核时网关再判一次基线） */
export function selectableValues(k: Pick<ConfigChangeKey, 'values' | 'current'>): string[] {
  const cur = k.current?.state === 'SET' ? k.current.value : null;
  return k.values.filter(v => v !== cur);
}

/** 发起按钮能不能点；不能时给原因 */
export function submitBlockedReason(k: Pick<ConfigChangeKey, 'open_change_id'>, ctx: { executor: boolean; twoFactorReady: boolean }): string {
  if (!ctx.executor) return '执行器未开启（OPS_CONFIG_EXECUTOR_ENABLED=false），暂不能发起';
  if (!ctx.twoFactorReady) return '二次验证服务未就绪（平台员工与权限未上线），暂不能发起 L3 操作';
  if (k.open_change_id) return `已有未完成的变更单 #${k.open_change_id}`;
  return '';
}

export function reasonError(reason: string): string {
  const n = [...reason.trim()].length;
  if (n < 5) return '请填写变更原因（至少 5 个字）';
  if (n > 500) return '原因最多 500 字';
  return '';
}

/** 「待执行 / 执行中」的单子：组件 AdminReviewPanel 只管待复核，这里另外列出来，可撤回 / 拒绝 */
export function inFlight(items: ConfigChange[]): ConfigChange[] {
  return items.filter(i => i.status === 'approved' || i.status === 'running');
}

export function finished(items: ConfigChange[]): ConfigChange[] {
  return items.filter(i => !['pending', 'approved', 'running'].includes(i.status));
}
