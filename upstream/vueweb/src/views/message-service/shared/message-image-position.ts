/** 远端任务用 top/bottom，页面模型统一用 above/below。 */
export type MessageImagePosition = 'above' | 'below';

export function normalizeMessageImagePosition(value: unknown): MessageImagePosition | undefined {
  const raw = String(value ?? '')
    .trim()
    .toLowerCase();
  if (raw === 'bottom' || raw === 'below') return 'below';
  if (raw === 'top' || raw === 'above') return 'above';
  return undefined;
}

/** 收件箱行可能把任务字段平铺，也可能放在 taskmessage/task 内。 */
export function readMessageImagePosition(
  row: Record<string, unknown>,
): MessageImagePosition | undefined {
  const direct = normalizeMessageImagePosition(
    row.imageposition ?? row.imagePosition ?? row.image_position,
  );
  if (direct) return direct;
  for (const key of ['taskmessage', 'taskMessage', 'task']) {
    const nested = row[key];
    if (nested && typeof nested === 'object' && !Array.isArray(nested)) {
      const task = nested as Record<string, unknown>;
      const position = normalizeMessageImagePosition(
        task.imageposition ?? task.imagePosition ?? task.image_position,
      );
      if (position) return position;
    }
  }
  return undefined;
}
