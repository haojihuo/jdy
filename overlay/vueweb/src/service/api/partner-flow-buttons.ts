/**
 * 审核节点可用按钮。与后端 ReviewService 口径一致：节点 config 没写 buttons（或没写某个键）时，
 * 通过 / 驳回 / 退回默认可用，只有显式 false 才隐藏；转交 / 加签要显式打开才显示。
 * 兼容数组写法（['approve','reject']）。
 */
export function reviewButtonsOf(raw: unknown): string[] {
  const DEFAULTS = ['approve', 'reject', 'return'];
  if (Array.isArray(raw)) {
    const list = raw.map((x) => String(x)).filter(Boolean);
    return list.length ? list : DEFAULTS;
  }
  const map = raw && typeof raw === 'object' ? (raw as Record<string, unknown>) : {};
  const out = DEFAULTS.filter((k) => map[k] !== false);
  for (const [k, v] of Object.entries(map)) {
    if (v !== false && v !== null && v !== undefined && !out.includes(k)) out.push(k);
  }
  return out;
}
