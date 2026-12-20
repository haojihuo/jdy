export type FlowRunStatusTagType = 'success' | 'info' | 'warning' | 'danger';

/**
 * 将 `df_flow_runs.status` 等后端枚举转为中文标签 + Tag 类型，用于列表与详情统一展示。
 */
export function getRunStatusDisplay(status: unknown): {
  label: string;
  type: FlowRunStatusTagType;
} {
  const raw = String(status ?? '')
    .trim()
    .toLowerCase();
  if (raw === '') return { label: '-', type: 'info' };

  const map: Record<string, { label: string; type: FlowRunStatusTagType }> = {
    success: { label: '成功', type: 'success' },
    failed: { label: '失败', type: 'danger' },
    running: { label: '运行中', type: 'warning' },
    pending: { label: '待执行', type: 'info' },
    cancelled: { label: '已取消', type: 'info' },
  };

  if (map[raw]) return map[raw];

  return { label: String(status).trim() || '-', type: 'info' };
}
