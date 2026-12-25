import {
  FORMULA_COMMON_SNIPPETS,
  FORMULA_FUNCTION_CATALOG,
  type FormulaFunctionDef,
} from '@/views/basic-settings/data-factory/constants/formulaFunctionCatalog';
import { scanFormulaReferences } from '@/features/formula-editor/utils/formula-atoms';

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

/** 日期推算的常用写法。[日期]、[月数] 这类是占位，点进去后换成表单里的字段；没换完不让保存 */
const DATE_TEMPLATE_GROUP = '日期推算';

const DATE_TEMPLATES: Array<[name: string, help: string, snippet: string]> = [
  [
    '往后推几天',
    '在日期上加若干天，往前推把天数写成负数。',
    'IF(ISEMPTY([天数]),"",DATEDELTA([日期],[天数]))',
  ],
  ['往后推几周', '在日期上加若干周。', 'IF(ISEMPTY([周数]),"",DATEDELTA([日期],7*[周数]))'],
  [
    '往后推几个月',
    '在日期上加若干个月，往前推写 -1*[月数]。1 月 31 日推 1 个月得 2 月最后一天。',
    'EDATE([日期],[月数])',
  ],
  ['往后推几年', '在日期上加若干年，2 月 29 日推 1 年得 2 月 28 日。', 'EDATE([日期],12*[年数])'],
  ['月初', '日期所在月的第一天。', 'DATE_FORMAT([日期],"%Y-%m-01")'],
  ['月末', '日期所在月的最后一天。', 'DATEDELTA(DATE_FORMAT(EDATE([日期],1),"%Y-%m-01"),-1)'],
  [
    '季末',
    '日期所在季度的最后一天。',
    'DATEDELTA(DATE_FORMAT(EDATE([日期],CEIL(MONTH([日期])/3)*3-MONTH([日期])+1),"%Y-%m-01"),-1)',
  ],
  ['年末', '日期所在年的 12 月 31 日。', 'YEAREND([日期])'],
  ['相差几天', '结束日期减开始日期，得天数。', 'DATEDIF([开始日期],[结束日期],"D")'],
  ['相差几个月', '从开始到结束满几个月，不满一个月不算。', 'DATEDIF([开始日期],[结束日期],"M")'],
  ['相差几年', '从开始到结束满几年，例如工龄、年龄。', 'DATEDIF([开始日期],[结束日期],"Y")'],
  [
    '有手填的就用手填的',
    '手填那一项有值就用它，没填才用推算出来的。',
    'IF(ISEMPTY([手填日期]),EDATE([日期],[月数]),[手填日期])',
  ],
];

/** 模板里的占位名；保存时还留着、表单里又没有同名字段，就提醒换掉 */
const TEMPLATE_PLACEHOLDERS = new Set(
  DATE_TEMPLATES.flatMap(([, , snippet]) => scanFormulaReferences(snippet).map((ref) => ref.label)),
);

/** 模板占位没换成真字段时返回提示 */
export function formulaPlaceholderError(formulaText: string, fieldLabels: string[]): string {
  const known = new Set(fieldLabels.map((label) => label.trim()));
  const left = scanFormulaReferences(formulaText)
    .map((ref) => ref.label)
    .filter((label) => TEMPLATE_PLACEHOLDERS.has(label) && !known.has(label));
  if (!left.length) return '';
  return `请把 ${[...new Set(left)].map((label) => `[${label}]`).join('、')} 换成左侧列表里的字段。`;
}

/** 表单里常用的日期函数，说明取自公共目录 */
const DATE_FUNCTION_NAMES = new Set([
  'EDATE',
  'DATEDIF',
  'DATEDELTA',
  'DATE',
  'YEAR',
  'MONTH',
  'DAY',
  'YEARBEGIN',
  'YEAREND',
  'WORKDAY',
  'NETWORKDAYS',
]);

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

/** 默认值公式：常用 + 日期推算模板 + 数学/文本/逻辑 + 时间函数 */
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

  for (const [name, help, insertSnippet] of DATE_TEMPLATES) {
    out.push({
      name,
      group: DATE_TEMPLATE_GROUP,
      help: `${help}写法：${insertSnippet}`,
      insertSnippet,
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
  for (const item of FORMULA_FUNCTION_CATALOG.flatMap((category) => category.items)) {
    if (DATE_FUNCTION_NAMES.has(item.name)) out.push(mapDefToCatalogItem('时间函数', item));
  }

  return out;
}

export function defaultValueFormulaFnTypeLabel(groupName: string): string {
  if (groupName === '数学函数' || groupName === '常用函数') return '数字';
  if (groupName === '文本函数') return '文本';
  if (groupName === '时间函数' || groupName === DATE_TEMPLATE_GROUP) return '日期';
  if (groupName === '逻辑函数') return '布尔';
  return '文本';
}

export function defaultValueFormulaFieldTypeLabel(type: string): string {
  if (type === 'number') return '数字';
  if (type === 'checkbox' || type === 'multi_select') return '数组';
  if (type === 'date_time' || type === 'date_range') return '日期';
  return '文本';
}
