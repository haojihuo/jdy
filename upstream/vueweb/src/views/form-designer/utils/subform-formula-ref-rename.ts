import {
  formatBracketFormulaRef,
  rewriteFormulaReferences,
} from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../types/schema';

const FORMULA_TEXT_KEYS = ['defaultFormulaText', 'formulaText'] as const;

function columnLabel(field: FieldSchema): string {
  return String(field.label || '').trim();
}

/** 属于这个子表自己的列。嵌套子表的列用它们自己的标题，不算在内。 */
function ownColumns(subform: FieldSchema): FieldSchema[] {
  const columns: FieldSchema[] = [];

  const walk = (nodes: FieldSchema[]): void => {
    for (const node of nodes) {
      if (node.type === 'tabs') {
        walk(node.children ?? []);
      } else if (node.type !== 'subform') {
        columns.push(node);
      }
    }
  };

  walk(subform.children ?? []);
  return columns;
}

function replaceExactBracketRefs(text: string, pairs: Map<string, string>): string {
  if (!pairs.size || !text.includes('[')) return text;
  return rewriteFormulaReferences(text, (ref, whole) => {
    const next = ref.kind === 'bracket' ? pairs.get(ref.label) : undefined;
    return next ? formatBracketFormulaRef(next) : whole;
  });
}

function rewriteFormulas(subform: FieldSchema, pairs: Map<string, string>): void {
  if (!pairs.size) return;

  const walk = (nodes: FieldSchema[]): void => {
    for (const node of nodes) {
      if (node.type !== 'subform') {
        const settings = node.specialSettings;
        for (const key of FORMULA_TEXT_KEYS) {
          const current = settings?.[key];
          if (typeof current === 'string' && current.includes('[')) {
            settings[key] = replaceExactBracketRefs(current, pairs);
          }
        }
        if (node.type === 'tabs' && node.children?.length) walk(node.children);
      }
    }
  };

  walk(subform.children ?? []);
}

/** 子表改标题：只改写该子表内部公式里的「旧标题-列名」。 */
export function retargetSubformLabelFormulas(
  subform: FieldSchema,
  previousLabel: string,
  nextLabel: string,
): void {
  const previous = previousLabel.trim();
  const next = nextLabel.trim();
  if (!previous || !next || previous === next) return;

  const pairs = new Map<string, string>();
  for (const column of ownColumns(subform)) {
    const label = columnLabel(column);
    if (label) {
      pairs.set(`${previous}-${label}`, `${next}-${label}`);
      pairs.set(`${previous}.${label}`, `${next}.${label}`);
    }
  }
  rewriteFormulas(subform, pairs);
}

/** 子表列改标题：只改写该子表内部公式里带这个列名的引用。 */
export function retargetSubformColumnFormulas(
  subform: FieldSchema,
  previousColumnLabel: string,
  nextColumnLabel: string,
): void {
  const previous = previousColumnLabel.trim();
  const next = nextColumnLabel.trim();
  const subformLabel = columnLabel(subform);
  if (!previous || !next || previous === next || !subformLabel) return;

  const pairs = new Map<string, string>([
    [`${subformLabel}-${previous}`, `${subformLabel}-${next}`],
    [`${subformLabel}.${previous}`, `${subformLabel}.${next}`],
    [previous, next],
  ]);
  rewriteFormulas(subform, pairs);
}
