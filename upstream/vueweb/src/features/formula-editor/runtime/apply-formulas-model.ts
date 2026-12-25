import { buildLabelToModelKeyMap, evaluateFormula } from './formula-evaluator';
import { isFormulaField } from './formula-field';
import { orderFieldDependencies, parseFormulaDependencyLabels } from './formula-dependencies';
import type { RuntimeFormulaField } from './types';

const MAX_PASSES = 8;

export interface ComputeFormulaUpdatesOptions {
  /** number 字段在「无计算结果」时写入的值，Cube 弹框用 ''，预览可用 undefined */
  numberEmptyValue?: unknown;
}

function sameModelCell(a: unknown, b: unknown): boolean {
  if (Object.is(a, b)) return true;
  if ((a === '' || a === null || a === undefined) && (b === '' || b === null || b === undefined)) {
    return true;
  }
  if (typeof a === 'number' && typeof b === 'number' && Number.isFinite(a) && Number.isFinite(b)) {
    return a === b;
  }
  if (typeof a === 'string' && typeof b === 'string') {
    return a === b;
  }
  return false;
}

function normalizeComputedValue(
  field: RuntimeFormulaField,
  value: number | string | null,
  numberEmptyValue: unknown,
): unknown {
  if (value === null) {
    return String(field.type || '') === 'number' ? numberEmptyValue : '';
  }
  if (String(field.type || '') === 'number') {
    if (typeof value === 'number') return value;
    const n = Number(value);
    return Number.isFinite(n) ? n : numberEmptyValue;
  }
  return typeof value === 'string' ? value : String(value);
}

function collectFormulaRoundPatches(
  fields: RuntimeFormulaField[],
  working: Record<string, unknown>,
  options: { numberEmptyValue: unknown; blocked: Set<string> },
): Record<string, unknown> {
  const round: Record<string, unknown> = {};
  const { numberEmptyValue, blocked } = options;
  for (const field of fields.filter((item) => !blocked.has(item.key))) {
    const formulaText = isFormulaField(field.specialSettings)
      ? String(field.specialSettings?.formulaText ?? '').trim()
      : '';
    if (formulaText) {
      const labelMap = buildLabelToModelKeyMap(fields, { excludeKey: field.key });
      const res = evaluateFormula(formulaText, working, labelMap);
      if (res.ok) {
        const nextVal = normalizeComputedValue(field, res.value, numberEmptyValue);
        const cur = working[field.key];
        if (!sameModelCell(cur, nextVal)) {
          round[field.key] = nextVal;
        }
      } else {
        // eslint-disable-next-line no-console
        console.warn('[formula-runtime]', field.key, res.error || 'EVAL_FAILED');
      }
    }
  }
  return round;
}

/**
 * 对同一平面字段列表计算所有公式字段应有值，返回需 merge 到 model 的补丁（不含未变化项）。
 */
export function computeFormulaUpdatesForFlatModel(
  model: Record<string, unknown>,
  fields: RuntimeFormulaField[],
  options?: ComputeFormulaUpdatesOptions,
): Record<string, unknown> {
  const graph = new Map<string, string[]>();
  const labels = buildLabelToModelKeyMap(fields);
  for (const field of fields) {
    const text = isFormulaField(field.specialSettings)
      ? String(field.specialSettings?.formulaText ?? '')
      : '';
    graph.set(
      field.key,
      parseFormulaDependencyLabels(text).flatMap((label) => {
        const key = labels.get(label);
        return key ? [key] : [];
      }),
    );
  }
  const { blocked } = orderFieldDependencies(graph);
  const numberEmptyValue = options?.numberEmptyValue ?? '';
  const working: Record<string, unknown> = { ...model };
  const finalPatch: Record<string, unknown> = {};

  let stopPasses = false;
  for (let pass = 0; pass < MAX_PASSES && !stopPasses; pass += 1) {
    const round = collectFormulaRoundPatches(fields, working, { numberEmptyValue, blocked });

    if (!Object.keys(round).length) {
      stopPasses = true;
    } else {
      Object.assign(working, round);
      Object.assign(finalPatch, round);
    }
  }

  return finalPatch;
}
