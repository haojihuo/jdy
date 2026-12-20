import {
  FORMULA_COMMON_SNIPPETS,
  FORMULA_FUNCTION_CATALOG,
  type FormulaFunctionDef,
} from '@/views/basic-settings/data-factory/constants/formulaFunctionCatalog';

export type DefaultValueFormulaCatalogItem = {
  name: string;
  group: string;
  help: string;
  insertSnippet?: string;
};

const ALLOWED_CATEGORY_TITLES = new Set(['数学函数', '文本函数', '逻辑函数']);

/** 时间函数：默认值公式专用，与运行时 NOW/TODAY/TIMEH/TIMEM/TIMES/TIMED 求值对齐 */
const TIME_FUNCTION_ITEMS: DefaultValueFormulaCatalogItem[] = [
  { name: 'NOW', group: '时间函数', help: '返回当前日期时间。示例：NOW()', insertSnippet: 'NOW()' },
  {
    name: 'TODAY',
    group: '时间函数',
    help: '返回当前日期。示例：TODAY()',
    insertSnippet: 'TODAY()',
  },
  {
    name: 'TIMEH',
    group: '时间函数',
    help: '返回时间差的整数小时数，保留整数部分，向零取整。2.5 小时返回 2，-2.5 小时返回 -2。示例：TIMEH([完成时间]-[开始维修时间])。需要按分钟精度计算小数小时，可用 TIMEM([完成时间]-[开始维修时间])/60。',
    insertSnippet: 'TIMEH()',
  },
  {
    name: 'TIMEM',
    group: '时间函数',
    help: '返回时间差的整数分钟数，保留整数部分，向零取整。2.5 分钟返回 2，-2.5 分钟返回 -2。示例：TIMEM([完成时间]-[开始维修时间])。',
    insertSnippet: 'TIMEM()',
  },
  {
    name: 'TIMES',
    group: '时间函数',
    help: '返回时间差的整数秒数，保留整数部分，向零取整。2.5 秒返回 2，-2.5 秒返回 -2。示例：TIMES([完成时间]-[开始维修时间])。',
    insertSnippet: 'TIMES()',
  },
  {
    name: 'TIMED',
    group: '时间函数',
    help: '返回时间差的整数天数，保留整数部分，向零取整。2.5 天返回 2，-2.5 天返回 -2。示例：TIMED([完成时间]-[开始维修时间])。',
    insertSnippet: 'TIMED()',
  },
];

function mapDefToCatalogItem(
  group: string,
  def: FormulaFunctionDef,
): DefaultValueFormulaCatalogItem {
  const help =
    def.name === 'SUMIF'
      ? '单个值满足条件时返回求和表达式，否则返回 0。条件字段是子表列时，按该子表逐行判断，把满足条件的结果相加。'
      : def.description || def.usage || def.example || '';
  return {
    name: def.name,
    group,
    help,
    insertSnippet: def.insertSnippet || def.template || `${def.name}()`,
  };
}

/** 默认值公式：常用 + 数学/文本/逻辑 + 时间函数（不含其他函数类别） */
export function buildDefaultValueFormulaCatalog(): DefaultValueFormulaCatalogItem[] {
  const out: DefaultValueFormulaCatalogItem[] = [];

  for (const snippet of FORMULA_COMMON_SNIPPETS) {
    out.push({
      name: snippet.label,
      group: '常用函数',
      help: `插入 ${snippet.label} 函数模板`,
      insertSnippet: snippet.snippet,
    });
  }

  for (const category of FORMULA_FUNCTION_CATALOG) {
    if (!ALLOWED_CATEGORY_TITLES.has(category.title)) {
      /* skip other categories */
    } else {
      for (const item of category.items) {
        out.push(mapDefToCatalogItem(category.title, item));
      }
    }
  }

  out.push(...TIME_FUNCTION_ITEMS);

  return out;
}

export function defaultValueFormulaFnTypeLabel(groupName: string): string {
  if (groupName === '数学函数' || groupName === '常用函数') return '数字';
  if (groupName === '文本函数') return '文本';
  if (groupName === '时间函数') return '日期';
  if (groupName === '逻辑函数') return '布尔';
  return '文本';
}

export function defaultValueFormulaFieldTypeLabel(type: string): string {
  if (type === 'number') return '数字';
  if (type === 'checkbox' || type === 'multi_select') return '数组';
  if (type === 'date_time' || type === 'date_range') return '日期';
  return '文本';
}
