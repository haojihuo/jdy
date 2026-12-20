/**
 * 列设置节点校验（与 FlowDesignerPage.validateFlowForPublish 中列设置分支语义一致）。
 */
import type { CleanNodeConfig } from '../types/cleanNode';
import {
  FILTER_PUBLISH_ALLOWED_OPS,
  collectFilterTreeValidationErrors,
  collectInvalidFilterOperators,
} from './filterTree';

export type ColumnSettingGraphCounts = {
  incoming: number;
  outgoing: number;
};

export type ColumnSettingValidationOptions = {
  /** filter 节点额外校验筛选树与运算符 */
  includeFilterValidation?: boolean;
};

/** 列设置 / 清洗节点：入线、出线、有效字段、输出列名重复、公式列、可选筛选树 */
export function collectColumnSettingValidationErrors(
  norm: CleanNodeConfig,
  graph: ColumnSettingGraphCounts,
  options?: ColumnSettingValidationOptions,
): string[] {
  const errs: string[] = [];
  const inc = graph.incoming;
  const outc = graph.outgoing;

  if (inc < 1) errs.push('最少需要1条入线');
  else if (inc > 1) errs.push('须仅有1条入线');
  if (outc < 1) errs.push('最少需要1条出线');

  const hasValidFormula = norm.formula_fields.some((ff) => {
    if (ff.name.trim() === '') return false;
    const k = ff.calc_kind ?? 'formula';
    if (k === 'rank' || k === 'cumulative')
      return Boolean((ff.source_field ?? ff.expression).trim());
    return ff.expression.trim() !== '';
  });
  const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '');
  if (!hasValidFormula && !hasEnabledField) errs.push('至少选择1个有效字段');

  const outLabels = new Set<string>();
  for (const f of norm.selected_fields) {
    if (!f.enabled) continue;
    const nm = f.name.trim();
    if (nm === '') {
      errs.push('已启用字段须填写输出名称');
      break;
    }
    if (outLabels.has(nm)) {
      errs.push(`输出列名重复：${nm}`);
      break;
    }
    outLabels.add(nm);
  }
  for (const ff of norm.formula_fields) {
    const nm = ff.name.trim();
    const k = ff.calc_kind ?? 'formula';
    const src = (ff.source_field ?? ff.expression).trim();
    if (nm === '') {
      errs.push('公式列须填写名称');
      break;
    }
    if ((k === 'rank' || k === 'cumulative') && src === '') {
      errs.push('排名/累加列须选择引用字段');
      break;
    }
    if (k === 'formula' && ff.expression.trim() === '') {
      errs.push('公式列须填写名称与表达式');
      break;
    }
    if (outLabels.has(nm)) {
      errs.push(`输出列名重复：${nm}`);
      break;
    }
    outLabels.add(nm);
  }

  if (options?.includeFilterValidation) {
    const opErr = collectInvalidFilterOperators(norm.filters, FILTER_PUBLISH_ALLOWED_OPS);
    const filterMsgs = [
      ...collectFilterTreeValidationErrors(norm.filters),
      ...(opErr ? [opErr] : []),
    ];
    errs.push(...filterMsgs);
  }

  return errs;
}
