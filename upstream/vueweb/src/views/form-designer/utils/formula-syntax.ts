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

/** 公式程序（cleanNodePreview.ts、服务端 CellFormula.php）认识的全部函数 */
export const SUPPORTED_FORMULA_FUNCTIONS: ReadonlySet<string> = new Set(
  (
    'SUM AVERAGE PRODUCT MAX MIN COUNT COUNTIF SUMIF LARGE SMALL MOD POWER SQRT LOG INT CEILING CEIL FLOOR ABS ' +
    'ROUND FIXED RAND RADIANS SIN COS COT ' +
    'IF IFS AND OR XOR NOT TRUE FALSE ISEMPTY ISNULL HASEMPTYTEXT NUMBERCOMPARE TIMECOMPARE GE GT LT NE EQ ' +
    'CONCAT CONCATENATE ARRAYGET PINYINHEADCHAR REPLACE REPT RMBFORMAT SEARCH SPLIT MID LEFT RIGHT TEXT TRIM ' +
    'UUID UPPER LOWER LENGTH LEN VALUE SUBSTRING ' +
    'DATE DATE_FORMAT DATEDELTA EDATE DATEDIF DAYBEGIN DAYEND DAYS DAYS360 NETWORKDAYS WORKDAY ISOWEEKNUM ' +
    'WEEKNUM YEARBEGIN YEAREND TIMESTAMP TIMED TIMEH TIMEM TIMES TIME HOUR MINUTE SECOND YEAR MONTH DAY ' +
    'CASCADEDATEINTERVAL CASCADEDATEINTERVALV2 NOW TODAY SYSTIME'
  ).split(' '),
);

/** 少写参数会算不出来的函数：名称 → 参数个数 */
const FIXED_ARGUMENTS: Record<string, number> = { EDATE: 2, DATEDIF: 3, DATEDELTA: 2 };

/** 某个左括号里的参数（按顶层逗号分），plain 里引号和引用已经换成等长占位 */
function callArguments(text: string, plain: string, open: number): string[] {
  const args: string[] = [];
  let depth = 0;
  let start = open + 1;
  for (let i = open; i < plain.length; i += 1) {
    const ch = plain[i];
    if (ch === '(') depth += 1;
    if (ch === ')') depth -= 1;
    if (depth === 0 || (depth === 1 && ch === ',')) {
      args.push(text.slice(start, i).trim());
      start = i + 1;
    }
    if (depth === 0) break;
  }
  return args;
}

/**
 * 函数名、中文符号、参数个数不对时返回提示，没有问题返回空串。
 * 只在设置公式时拦：公式程序遇到不认识的函数仍按 0 处理，已经存下来的表单不受影响。
 */
export function formulaFunctionError(formulaText: string): string {
  const text = String(formulaText ?? '');
  const chars = text.split('');
  for (const { start, end } of scanFormulaAtoms(text)) chars.fill('~', start, end);
  const plain = chars.join('');

  if (plain.includes('&')) return '公式里不支持用 & 连接文字，请改用 CONCAT。';

  let hasCall = false;
  for (const match of plain.matchAll(/([A-Za-z_\u4E00-\u9FFF][\w\u4E00-\u9FFF]*)(\s*)([(（])/g)) {
    const [whole, rawName, space, paren] = match;
    const name = rawName!.toUpperCase();
    const known = SUPPORTED_FORMULA_FUNCTIONS.has(name);
    if (paren === '（') {
      if (known) return `${rawName} 后面请用英文括号 ( )。`;
    } else {
      if (name === 'DATEDIFF')
        return '表单里没有 DATEDIFF，相差几天请写 DATEDIF(开始, 结束, "D")。';
      if (!known) return `不认识「${rawName}」这个函数，请从右侧函数列表里选。`;
      if (space) return `${rawName} 和括号之间不能有空格。`;
      hasCall = true;
      const want = FIXED_ARGUMENTS[name];
      if (want) {
        const args = callArguments(text, plain, match.index + whole.length - 1);
        if (args.length !== want || args.some((arg) => !arg))
          return `${rawName} 要填 ${want} 项，用英文逗号隔开。`;
        const unit = args[2];
        if (name === 'DATEDIF' && unit && /^["']/.test(unit) && !/^(["'])[dmy]\1$/i.test(unit))
          return 'DATEDIF 的单位只能是 "D"（天）、"M"（月）、"Y"（年）。';
      }
    }
  }
  if (hasCall && /[，）]/.test(plain)) return '公式里有中文逗号或中文括号，请改成英文的。';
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
