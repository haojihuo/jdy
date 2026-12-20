import { scanFormulaAtoms } from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../types/schema';
import { readDefaultFormulaText, readDefaultMode } from './default-value-utils';

/**
 * 括号、引号或字段引用未闭合时返回提示。
 * 空公式可以保存（用于清空）；SUM() 这种括号完整、没有参数的写法不视为错误。
 */
export function formulaSyntaxError(formulaText: string): string {
  const text = String(formulaText ?? '');
  if (!text.trim()) return '';

  let paren = 0;
  const atoms = new Map(scanFormulaAtoms(text).map((atom) => [atom.start, atom]));

  for (let i = 0; i < text.length; i += 1) {
    const ch = text[i];
    const atom = atoms.get(i);
    if (atom) {
      if (!atom.closed && atom.kind === 'string') return '公式不完整：引号未闭合。';
      if (!atom.closed && atom.kind === 'bracket') return '公式不完整：字段引用的中括号未闭合。';
      i = atom.end - 1;
    } else if (ch === ']') {
      return '公式不完整：存在多余的右中括号。';
    } else if (ch === '(') {
      paren += 1;
    } else if (ch === ')') {
      if (paren === 0) return '公式不完整：存在多余的右括号。';
      paren -= 1;
    }
  }

  if (paren > 0) return '公式不完整：括号未闭合。';
  return '';
}

export interface IncompleteFormulaField {
  id: string;
  label: string;
}

/** 默认值公式括号不完整的字段，供运行态提示。不含可正常计算的公式。 */
export function listIncompleteDefaultFormulaFields(
  fields: FieldSchema[],
): IncompleteFormulaField[] {
  const out: IncompleteFormulaField[] = [];

  const visit = (field: FieldSchema) => {
    if (
      readDefaultMode(field.specialSettings) === 'formula' &&
      formulaSyntaxError(readDefaultFormulaText(field.specialSettings))
    ) {
      out.push({ id: field.id, label: String(field.label || field.id) });
    }
  };

  const walk = (list: FieldSchema[]) => {
    for (const field of list) {
      if (field.type === 'subform') {
        for (const column of field.children ?? []) visit(column);
      } else if (field.type === 'tabs') {
        if (field.children?.length) walk(field.children);
      } else {
        visit(field);
      }
    }
  };

  walk(fields);
  return out;
}
