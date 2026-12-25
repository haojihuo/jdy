/**
 * 配置了 `specialSettings.formulaText`（非空白）即视为公式字段。
 * 不参与设计器拖拽/属性面板逻辑，仅运行时识别用。
 */
export function isFormulaField(
  specialSettings: Record<string, unknown> | null | undefined,
): boolean {
  const raw = specialSettings?.formulaText;
  const t = typeof raw === 'string' ? raw.trim() : '';
  return t.length > 0;
}
