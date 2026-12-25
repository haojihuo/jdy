/**
 * 分文件补丁 · SMART-E1（2026-12-23）：通用日期推算 EDATE / DATEDIF、公式设置时检查、算不出来的提示、
 * 关联取数在源表超过一页时改到服务端按条件查。由 /srv/jdy-work/SMARTE1/mkpatch.py 按差异生成，幂等。
 * 手机端同一套引擎由 mobile-h5/cli/gen-pc-engine.mjs 生成；服务端对应 overlay/newcube/services/forms-service/app/Jdy2Formula。
 */
import fs from "node:fs";

const OPS = [
 {
  "rel": "src/views/basic-settings/data-factory/constants/formulaFunctionCatalog.ts",
  "a": "      {\n        name: 'DATEDELTA',\n",
  "b": "      {\n        name: 'DATEDIF',\n        description:\n          '两个日期相差几天、满几个月、满几年。单位 \"D\" 天、\"M\" 月、\"Y\" 年；结束早于开始得负数，有一项没填就留空。',\n        usage: 'DATEDIF(开始, 结束, \"单位\")',\n        example: 'DATEDIF([入职日期],[离职日期],\"M\")',\n        insertSnippet: 'DATEDIF(, , \"M\")',\n      },\n      {\n        name: 'DATEDELTA',\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/constants/formulaFunctionCatalog.ts",
  "a": "        insertSnippet: 'DAYS360(, )',\n",
  "b": "        insertSnippet: 'DAYS360(, )',\n      },\n      {\n        name: 'EDATE',\n        description:\n          '往后推几个月，负数往前推；目标月没有这一天就取当月最后一天。按年推写成 12*年数。日期或月数没填就留空。',\n        usage: 'EDATE(日期, 月数)',\n        example: 'EDATE([开始日期],[有效月数])',\n        insertSnippet: 'EDATE(, )',\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "\n/** 解析为本地日历时刻；纯数字：>=1e12 视为毫秒，>=1e9 视为秒 */\n",
  "b": "\n/**\n * 只有日期的文字（2026-03-15）按 0 时区认；在西半球会落到前一天，这时改取当地零点。\n * 中国等东半球时区的结果不变。\n */\nfunction dateFromText(text: string): Date | null {\n  const ts = Date.parse(text);\n  if (Number.isNaN(ts)) return null;\n  const d = new Date(ts);\n  const m = /^(\\d{4})-(\\d{2})(?:-(\\d{2}))?$/.exec(text);\n  if (m && d.getDate() !== Number(m[3] ?? 1)) {\n    return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3] ?? 1));\n  }\n  return d;\n}\n\n/** 解析为本地日历时刻；纯数字：>=1e12 视为毫秒，>=1e9 视为秒 */\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    const ts = Date.parse(s.replace(/\\//g, '-'));\n    if (!Number.isNaN(ts)) return new Date(ts);\n",
  "b": "    const d = dateFromText(s.replace(/\\//g, '-'));\n    if (d) return d;\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const ts = Date.parse(normalized);\n  if (Number.isNaN(ts)) return null;\n  return new Date(ts);\n",
  "b": "  return dateFromText(normalized);\n}\n\n// --- EDATE / DATEDIF：只算年月日，和时区无关；与服务端 CellFormula 逐条对应 ---\n\n/** 日期看不懂、月数不是数字这类输入问题。结果一律留空，不得 0；原因交给填表页提示 */\nclass FormulaInputError extends Error {}\n\nlet inputIssues: string[] | null = null;\n\n/** 运行 run，期间公式遇到的输入问题逐条返回（去重） */\nexport function collectFormulaInputIssues(run: () => void): string[] {\n  const outer = inputIssues;\n  const issues: string[] = [];\n  inputIssues = issues;\n  try {\n    run();\n  } finally {\n    inputIssues = outer;\n  }\n  return [...new Set(issues)];\n}\n\nfunction blankOnInputError<T>(run: () => T): T | '' {\n  try {\n    return run();\n  } catch (error) {\n    if (!(error instanceof FormulaInputError)) throw error;\n    inputIssues?.push(error.message);\n    return '';\n  }\n}\n\ninterface CalendarDate {\n  y: number;\n  m: number;\n  d: number;\n  /** HH:mm:ss；输入只有日期时为空 */\n  time: string;\n}\n\nconst CALENDAR_TEXT =\n  /^(\\d{4})[-/](\\d{1,2})[-/](\\d{1,2})(?:[T\\s]+(\\d{1,2}):(\\d{1,2})(?::(\\d{1,2})(?:\\.\\d+)?)?)?$/;\nconst ZONED_TEXT =\n  /^\\d{4}-\\d{2}-\\d{2}T(?:[01]\\d|2[0-3]):[0-5]\\d(?::[0-5]\\d(?:\\.\\d{1,9})?)?(?:Z|[+-](?:[01]\\d|2[0-3]):[0-5]\\d)$/;\n\nfunction daysInMonth(y: number, m: number): number {\n  return new Date(Date.UTC(y, m, 0)).getUTCDate();\n}\n\n/** 空返回 null，看不懂抛 FormulaInputError */\nfunction readCalendarDate(expr: string, row: Record<string, unknown>): CalendarDate | null {\n  const s = evalStringy(expr.trim(), row).trim();\n  if (!s) return null;\n  const bad = new FormulaInputError(`日期「${s.slice(0, 30)}」不对`);\n  const m = CALENDAR_TEXT.exec(s);\n  if (m) {\n    const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];\n    const [h, i, sec] = [Number(m[4] ?? 0), Number(m[5] ?? 0), Number(m[6] ?? 0)];\n    if (y < 1000 || mo < 1 || mo > 12 || d < 1 || d > daysInMonth(y, mo)) throw bad;\n    if (h > 23 || i > 59 || sec > 59) throw bad;\n    const time = m[4] === undefined ? '' : `${pad2(h)}:${pad2(i)}:${pad2(sec)}`;\n    return { y, m: mo, d, time };\n  }\n  if (ZONED_TEXT.test(s)) {\n    if (Number(s.slice(8, 10)) > daysInMonth(Number(s.slice(0, 4)), Number(s.slice(5, 7))))\n      throw bad;\n  } else if (!/^-?\\d+(\\.\\d+)?$/.test(s)) {\n    throw bad;\n  }\n  const at = parseToDate(s);\n  if (!at || !(at.getFullYear() >= 1000 && at.getFullYear() <= 9999)) throw bad;\n  return {\n    y: at.getFullYear(),\n    m: at.getMonth() + 1,\n    d: at.getDate(),\n    time: `${pad2(at.getHours())}:${pad2(at.getMinutes())}:${pad2(at.getSeconds())}`,\n  };\n}\n\n/**\n * 月数。没填返回 null，不是数字抛 FormulaInputError。\n * 乘除有一项没填就算没填；加减里没填的当 0，都没填才算没填；IF / IFS 只看选中的那一支。\n */\nfunction evalAmount(expr: string, row: Record<string, unknown>): number | null {\n  const t = stripOuterParentheses(expr.trim());\n  if (!t) return null;\n  const add = findLastTopLevelBinaryChar(t, '+-');\n  if (add !== null && t.slice(0, add).trim() && t.slice(add + 1).trim()) {\n    const l = evalAmount(t.slice(0, add), row);\n    const r = evalAmount(t.slice(add + 1), row);\n    if (l === null && r === null) return null;\n    return t[add] === '+' ? (l ?? 0) + (r ?? 0) : (l ?? 0) - (r ?? 0);\n  }\n  if ((t[0] === '-' || t[0] === '+') && t.length > 1) {\n    const v = evalAmount(t.slice(1), row);\n    return v !== null && t[0] === '-' ? -v : v;\n  }\n  const mul = findLastTopLevelBinaryChar(t, '*/');\n  if (mul !== null && t.slice(0, mul).trim() && t.slice(mul + 1).trim()) {\n    const l = evalAmount(t.slice(0, mul), row);\n    const r = evalAmount(t.slice(mul + 1), row);\n    if (l === null || r === null) return null;\n    if (t[mul] === '*') return l * r;\n    if (r === 0) throw new FormulaInputError('除数是 0');\n    return l / r;\n  }\n  const up = t.toUpperCase();\n  if (up.startsWith('IFS(')) {\n    const parts = splitTopLevelComma(balancedInner(t, 'IFS'));\n    for (let i = 0; i + 1 < parts.length; i += 2) {\n      if (evalConditionOrNumeric(parts[i].trim(), row)) return evalAmount(parts[i + 1], row);\n    }\n    return null;\n  }\n  if (up.startsWith('IF(')) {\n    const parts = splitTopLevelComma(balancedInner(t, 'IF'));\n    return evalAmount(\n      (evalConditionOrNumeric((parts[0] ?? '').trim(), row) ? parts[1] : parts[2]) ?? '',\n      row,\n    );\n  }\n  const v = evalGeneric(t, row);\n  if (isLogicEmptyValue(v)) return null;\n  const s = String(v).replace(/,/g, '').trim();\n  const n = typeof v === 'number' ? v : Number(s);\n  if (!Number.isFinite(n) || (typeof v !== 'number' && !/^[+-]?(\\d+(\\.\\d*)?|\\.\\d+)$/.test(s))) {\n    throw new FormulaInputError(`「${String(v).slice(0, 30)}」不是数字`);\n  }\n  return n;\n}\n\n/** EDATE(日期, 月数)：往后推几个月，目标月没有这一天就取最后一天 */\nfunction evalEdateExpr(expr: string, row: Record<string, unknown>): string {\n  return blankOnInputError(() => {\n    const parts = splitTopLevelComma(balancedInner(expr, 'EDATE'));\n    const from = readCalendarDate(parts[0] ?? '', row);\n    const amount = evalAmount(parts[1] ?? '', row);\n    if (!from || amount === null) return '';\n    // 12*[年数] 这类乘法可能差一点点，先补回来再向零取整\n    const months = amount < 0 ? Math.ceil(amount - 1e-9) : Math.floor(amount + 1e-9);\n    const total = from.y * 12 + from.m - 1 + months;\n    const y = Math.floor(total / 12);\n    if (!(y >= 1000 && y <= 9999)) throw new FormulaInputError('推算结果超出范围');\n    const m = total - y * 12 + 1;\n    const date = `${y}-${pad2(m)}-${pad2(Math.min(from.d, daysInMonth(y, m)))}`;\n    return from.time ? `${date} ${from.time}` : date;\n  });\n}\n\n/** 从 a 到 b 满几个月，和 EDATE 同一套月底规则；b 早于 a 得负数 */\nfunction fullMonths(a: CalendarDate, b: CalendarDate): number {\n  const key = (x: CalendarDate) => x.y * 10000 + x.m * 100 + x.d;\n  if (key(a) > key(b)) return -fullMonths(b, a);\n  const n = (b.y - a.y) * 12 + b.m - a.m;\n  return b.d < Math.min(a.d, daysInMonth(b.y, b.m)) ? n - 1 : n;\n}\n\n/** DATEDIF(开始, 结束, \"D\" | \"M\" | \"Y\")：相差几天、满几个月、满几年，只看日期 */\nfunction evalDatedifExpr(expr: string, row: Record<string, unknown>): number | '' {\n  return blankOnInputError(() => {\n    const parts = splitTopLevelComma(balancedInner(expr, 'DATEDIF'));\n    const unit = evalStringy((parts[2] ?? '').trim(), row)\n      .trim()\n      .toUpperCase();\n    if (unit !== 'D' && unit !== 'M' && unit !== 'Y') {\n      throw new FormulaInputError('DATEDIF 的单位要写 \"D\"、\"M\" 或 \"Y\"');\n    }\n    const a = readCalendarDate(parts[0] ?? '', row);\n    const b = readCalendarDate(parts[1] ?? '', row);\n    if (!a || !b) return '';\n    if (unit === 'D') {\n      return Math.round((Date.UTC(b.y, b.m - 1, b.d) - Date.UTC(a.y, a.m - 1, a.d)) / 86400000);\n    }\n    const months = fullMonths(a, b);\n    // || 0：-0 要当 0\n    return (unit === 'Y' ? Math.trunc(months / 12) : months) || 0;\n  });\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  }\n  if (up.startsWith('DATEDELTA(')) {\n",
  "b": "  }\n  if (up.startsWith('EDATE(')) return evalEdateExpr(t, row);\n  if (up.startsWith('DATEDIF(')) return evalDatedifExpr(t, row);\n  if (up.startsWith('DATEDELTA(')) {\n"
 },
 {
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    return formatYmdHms(nd);\n",
  "b": "    // 有夏令时的时区按 24 小时加会差出一天，这时按日历加\n    const byDay = addCalendarDays(d, delta);\n    return formatYmdHms(formatYmd(nd) === formatYmd(byDay) ? nd : byDay);\n"
 },
 {
  "rel": "src/views/form-designer/modules/properties/specific/default-value-formula-dialog.vue",
  "a": "  defaultValueFormulaFnTypeLabel,\n",
  "b": "  defaultValueFormulaFnTypeLabel,\n  formulaPlaceholderError,\n"
 },
 {
  "rel": "src/views/form-designer/modules/properties/specific/default-value-formula-dialog.vue",
  "a": "import { formulaSyntaxError } from '../../../utils/formula-syntax';\n",
  "b": "import { formulaFunctionError, formulaSyntaxError } from '../../../utils/formula-syntax';\n"
 },
 {
  "rel": "src/views/form-designer/modules/properties/specific/default-value-formula-dialog.vue",
  "a": "  defaultOpenGroups: ['常用函数', '文本函数'],\n",
  "b": "  defaultOpenGroups: ['常用函数', '日期推算'],\n"
 },
 {
  "rel": "src/views/form-designer/modules/properties/specific/default-value-formula-dialog.vue",
  "a": "    const syntaxError = formulaSyntaxError(payload.formulaText);\n",
  "b": "    const syntaxError =\n      formulaSyntaxError(payload.formulaText) ||\n      formulaFunctionError(payload.formulaText) ||\n      formulaPlaceholderError(\n        payload.formulaText,\n        listFieldOptions().map((option) => option.label),\n      );\n"
 },
 {
  "rel": "src/views/form-designer/modules/runtime/form-runtime.vue",
  "a": "import { applyDefaultFormulasToSubformRows } from '../../utils/default-value-formula-runtime';\n",
  "b": "import {\n  applyDefaultFormulasToSubformRows,\n  listDefaultFormulaInputIssues,\n} from '../../utils/default-value-formula-runtime';\n"
 },
 {
  "rel": "src/views/form-designer/modules/runtime/form-runtime.vue",
  "a": "\nfunction updateFieldValue(fieldId: string, value: unknown) {\n",
  "b": "\nlet warnedFormulaInputIssues = '';\n\n/** 日期或月数不对、推算不出来时提示一次；改对以后再错会重新提示 */\nfunction notifyFormulaInputIssues(): void {\n  const issues = listDefaultFormulaInputIssues(runtimeFields.value, runtimeModel.value);\n  const text = issues.join('；');\n  if (text && text !== warnedFormulaInputIssues)\n    ElMessage.warning({ message: `算不出来，已留空。${text}`, grouping: true });\n  warnedFormulaInputIssues = text;\n}\n\nfunction updateFieldValue(fieldId: string, value: unknown) {\n"
 },
 {
  "rel": "src/views/form-designer/modules/runtime/form-runtime.vue",
  "a": "    notifyIncompleteDefaultFormulas(runtimeFields.value);\n  }\n\n",
  "b": "    notifyIncompleteDefaultFormulas(runtimeFields.value);\n  }\n\n  notifyFormulaInputIssues();\n\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "} from '@/views/basic-settings/data-factory/constants/formulaFunctionCatalog';\n",
  "b": "} from '@/views/basic-settings/data-factory/constants/formulaFunctionCatalog';\nimport { scanFormulaReferences } from '@/features/formula-editor/utils/formula-atoms';\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "\nfunction mapDefToCatalogItem(\n",
  "b": "\n/** 日期推算的常用写法。[日期]、[月数] 这类是占位，点进去后换成表单里的字段；没换完不让保存 */\nconst DATE_TEMPLATE_GROUP = '日期推算';\n\nconst DATE_TEMPLATES: Array<[name: string, help: string, snippet: string]> = [\n  [\n    '往后推几天',\n    '在日期上加若干天，往前推把天数写成负数。',\n    'IF(ISEMPTY([天数]),\"\",DATEDELTA([日期],[天数]))',\n  ],\n  ['往后推几周', '在日期上加若干周。', 'IF(ISEMPTY([周数]),\"\",DATEDELTA([日期],7*[周数]))'],\n  [\n    '往后推几个月',\n    '在日期上加若干个月，往前推写 -1*[月数]。1 月 31 日推 1 个月得 2 月最后一天。',\n    'EDATE([日期],[月数])',\n  ],\n  ['往后推几年', '在日期上加若干年，2 月 29 日推 1 年得 2 月 28 日。', 'EDATE([日期],12*[年数])'],\n  ['月初', '日期所在月的第一天。', 'DATE_FORMAT([日期],\"%Y-%m-01\")'],\n  ['月末', '日期所在月的最后一天。', 'DATEDELTA(DATE_FORMAT(EDATE([日期],1),\"%Y-%m-01\"),-1)'],\n  [\n    '季末',\n    '日期所在季度的最后一天。',\n    'DATEDELTA(DATE_FORMAT(EDATE([日期],CEIL(MONTH([日期])/3)*3-MONTH([日期])+1),\"%Y-%m-01\"),-1)',\n  ],\n  ['年末', '日期所在年的 12 月 31 日。', 'YEAREND([日期])'],\n  ['相差几天', '结束日期减开始日期，得天数。', 'DATEDIF([开始日期],[结束日期],\"D\")'],\n  ['相差几个月', '从开始到结束满几个月，不满一个月不算。', 'DATEDIF([开始日期],[结束日期],\"M\")'],\n  ['相差几年', '从开始到结束满几年，例如工龄、年龄。', 'DATEDIF([开始日期],[结束日期],\"Y\")'],\n  [\n    '有手填的就用手填的',\n    '手填那一项有值就用它，没填才用推算出来的。',\n    'IF(ISEMPTY([手填日期]),EDATE([日期],[月数]),[手填日期])',\n  ],\n];\n\n/** 模板里的占位名；保存时还留着、表单里又没有同名字段，就提醒换掉 */\nconst TEMPLATE_PLACEHOLDERS = new Set(\n  DATE_TEMPLATES.flatMap(([, , snippet]) => scanFormulaReferences(snippet).map((ref) => ref.label)),\n);\n\n/** 模板占位没换成真字段时返回提示 */\nexport function formulaPlaceholderError(formulaText: string, fieldLabels: string[]): string {\n  const known = new Set(fieldLabels.map((label) => label.trim()));\n  const left = scanFormulaReferences(formulaText)\n    .map((ref) => ref.label)\n    .filter((label) => TEMPLATE_PLACEHOLDERS.has(label) && !known.has(label));\n  if (!left.length) return '';\n  return `请把 ${[...new Set(left)].map((label) => `[${label}]`).join('、')} 换成左侧列表里的字段。`;\n}\n\n/** 表单里常用的日期函数，说明取自公共目录 */\nconst DATE_FUNCTION_NAMES = new Set([\n  'EDATE',\n  'DATEDIF',\n  'DATEDELTA',\n  'DATE',\n  'YEAR',\n  'MONTH',\n  'DAY',\n  'YEARBEGIN',\n  'YEAREND',\n  'WORKDAY',\n  'NETWORKDAYS',\n]);\n\nfunction mapDefToCatalogItem(\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "/** 默认值公式：常用 + 数学/文本/逻辑 + 时间函数（不含其他函数类别） */\n",
  "b": "/** 默认值公式：常用 + 日期推算模板 + 数学/文本/逻辑 + 时间函数 */\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "      insertSnippet: snippet.snippet,\n",
  "b": "      insertSnippet: snippet.snippet,\n    });\n  }\n\n  for (const [name, help, insertSnippet] of DATE_TEMPLATES) {\n    out.push({\n      name,\n      group: DATE_TEMPLATE_GROUP,\n      help: `${help}写法：${insertSnippet}`,\n      insertSnippet,\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "  out.push(...TIME_FUNCTION_ITEMS);\n",
  "b": "  out.push(...TIME_FUNCTION_ITEMS);\n  for (const item of FORMULA_FUNCTION_CATALOG.flatMap((category) => category.items)) {\n    if (DATE_FUNCTION_NAMES.has(item.name)) out.push(mapDefToCatalogItem('时间函数', item));\n  }\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-catalog.ts",
  "a": "  if (groupName === '时间函数') return '日期';\n",
  "b": "  if (groupName === '时间函数' || groupName === DATE_TEMPLATE_GROUP) return '日期';\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-runtime.ts",
  "a": "import { evaluateFormula } from '@/views/basic-settings/data-factory/utils/cleanNodePreview';\n",
  "b": "import {\n  collectFormulaInputIssues,\n  evaluateFormula,\n} from '@/views/basic-settings/data-factory/utils/cleanNodePreview';\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-formula-runtime.ts",
  "a": "\nexport async function applyDefaultFormulasToDialogModel(input: {\n",
  "b": "\nconst DATE_INPUT_FUNCTIONS = /\\b(EDATE|DATEDIF)\\s*\\(/i;\n\n/**\n * EDATE、DATEDIF 因为日期或月数不对而算不出来的字段，供填表页提示。\n * 每条形如「到期日：日期「abc」不对」，没有问题返回空数组。\n */\nexport function listDefaultFormulaInputIssues(\n  fields: FieldSchema[],\n  model: Record<string, unknown>,\n): string[] {\n  const out: string[] = [];\n  const isTarget = (field: FieldSchema) =>\n    readDefaultMode(field.specialSettings) === 'formula' &&\n    DATE_INPUT_FUNCTIONS.test(readDefaultFormulaText(field.specialSettings));\n  const add = (label: string, run: () => void) => {\n    for (const issue of collectFormulaInputIssues(run)) out.push(`${label}：${issue}`);\n  };\n\n  const targets: FieldSchema[] = [];\n  walkSchemaDefaultFormulaFields(fields, targets);\n  for (const field of targets.filter(isTarget)) {\n    add(String(field.label || field.id), () =>\n      resolveDefaultFormulaValue({\n        formulaText: readDefaultFormulaText(field.specialSettings),\n        targetFieldType: field.type,\n        model,\n        dialogFields: [],\n        schemaFields: fields,\n        excludeFieldId: field.id,\n      }),\n    );\n  }\n\n  const subforms: SubformDefaultFormulaTarget[] = [];\n  walkSubformDefaultFormulaTargets(fields, subforms);\n  for (const { subform, columns } of subforms) {\n    const rows = model[subform.id];\n    if (Array.isArray(rows) && columns.some(isTarget)) {\n      rows.forEach((row, index) => {\n        if (!row || typeof row !== 'object') return;\n        add(`${subform.label}第 ${index + 1} 行`, () =>\n          applyDefaultFormulasToSubformRows(\n            fields,\n            { ...model, [subform.id]: [{ ...row }] },\n            { recalculate: true },\n          ),\n        );\n      });\n    }\n  }\n  return out;\n}\n\nexport async function applyDefaultFormulasToDialogModel(input: {\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "let pageImpl: () => Promise<PageResult> = async () => ({ items: [], total: 0 });\n",
  "b": "let pageImpl: () => Promise<PageResult> = async () => ({ items: [], total: 0 });\nlet queryImpl: () => Promise<{ items: Array<Record<string, unknown>> }> = async () => ({\n  items: [],\n});\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "    return pageImpl();\n",
  "b": "    return pageImpl();\n  },\n  queryFormInstances() {\n    return queryImpl();\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "test('an incomplete candidate page preserves the previous value unless a match is found', async () => {\n",
  "b": "test('an incomplete candidate page asks the server and preserves the value only on failure', async (t) => {\n  t.after(() => {\n    queryImpl = async () => ({ items: [] });\n  });\n  queryImpl = async () => {\n    throw new Error('query failed');\n  };\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "  });\n\n  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);\n",
  "b": "  });\n\n  await assert.rejects(runtime.applyDefaultLinkagesToRuntimeModel(fields, model), /query failed/);\n  assert.equal(model.field_num, 1102);\n\n  queryImpl = async () => ({ items: [record('older record', 55)] });\n  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);\n  assert.equal(model.field_num, 1102);\n",
  "b": "  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);\n  assert.equal(model.field_num, 55);\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "test('the subform detail limit does not turn an incomplete search into a clear', async (t) => {\n",
  "b": "test('rows beyond the subform detail limit are looked up on the server', async (t) => {\n  queryImpl = async () => ({\n    items: [{ root_values: {}, subform_values: { source_subform: [{ num: 66 }] } }],\n  });\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "  t.after(() => {\n    delete sourceNumber.subform_field_id;\n  });\n  pageImpl = async () => ({\n",
  "b": "  t.after(() => {\n    delete sourceNumber.subform_field_id;\n    queryImpl = async () => ({ items: [] });\n  });\n  pageImpl = async () => ({\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-linkage-clear.server.test.ts",
  "a": "  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], model);\n  assert.equal(model.field_num, 1102);\n",
  "b": "  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], model);\n  assert.equal(model.field_num, 66);\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.test.ts",
  "a": "  getFormInstancePage,\n",
  "b": "  getFormInstancePage,\n  queryFormInstances,\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.test.ts",
  "a": "  getFormInstancePage: vi.fn(),\n",
  "b": "  getFormInstancePage: vi.fn(),\n  queryFormInstances: vi.fn(),\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.test.ts",
  "a": "    children: columns,\n  };\n}\n",
  "b": "    children: columns,\n  };\n}\n\ndescribe('linkage asks the server when the source form has more than one page', () => {\n  const page = (total: number) =>\n    mockedGetFormInstancePage.mockResolvedValue({\n      items: [{ mongo_instance_id: 'm1', root_values: { text: '别的', num: 1 } }],\n      pagination: { page: 1, per_page: 100, total, last_page: Math.ceil(total / 100) },\n    } as unknown as Awaited<ReturnType<typeof getFormInstancePage>>);\n  const answer = (items: unknown[]) =>\n    vi\n      .mocked(queryFormInstances)\n      .mockResolvedValue({ items } as unknown as Awaited<ReturnType<typeof queryFormInstances>>);\n  const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];\n\n  beforeEach(() => {\n    vi.clearAllMocks();\n    mockFilteredNumberApi(1);\n  });\n\n  it('fills the record found beyond the first page', async () => {\n    page(5000);\n    answer([{ root_values: { num: 42 }, subform_values: {} }]);\n    const model: Record<string, unknown> = { field_text: '老数据', field_num: '' };\n    await applyDefaultLinkagesToRuntimeModel(fields, model);\n    expect(model.field_num).toBe(42);\n    expect(vi.mocked(queryFormInstances).mock.calls[0]![0]).toMatchObject({\n      definition_id: 10,\n      per_page: 1,\n      sort_field: '',\n      field_ids: ['num'],\n      filters: [{ fieldId: 'text', operator: 'eq', value: ['老数据'] }],\n    });\n  });\n\n  it('clears on no match, keeps on failure, and skips the query when not needed', async () => {\n    page(5000);\n    answer([]);\n    const model: Record<string, unknown> = { field_text: '没有', field_num: 7 };\n    await applyDefaultLinkagesToRuntimeModel(fields, model);\n    expect(model.field_num).toBe('');\n\n    vi.mocked(queryFormInstances).mockRejectedValue(new Error('403'));\n    model.field_num = 7;\n    await applyDefaultLinkagesToRuntimeModel(fields, model).catch(() => undefined);\n    expect(model.field_num).toBe(7);\n\n    vi.mocked(queryFormInstances).mockClear();\n    model.field_text = '别的';\n    await applyDefaultLinkagesToRuntimeModel(fields, model);\n    expect(model.field_num).toBe(1);\n    page(1);\n    model.field_text = '没有';\n    await applyDefaultLinkagesToRuntimeModel(fields, model);\n    expect(queryFormInstances).not.toHaveBeenCalled();\n  });\n});\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.ts",
  "a": "  getFormInstancePage,\n",
  "b": "  getFormInstancePage,\n  queryFormInstances,\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.ts",
  "a": "  type SelectDataFilterEvalContext,\n",
  "b": "  type SelectDataFilterEvalContext,\n  buildLinkageServerQuery,\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.ts",
  "a": "\n/** 查询完成后写回目标字段。keep 表示配置无效或筛选条件已变，不能拿来清空。请求失败会抛出，同样不写回。 */\n",
  "b": "\n/** 最近一页里没有匹配、源表又不止一页时，让服务端在全部数据里按条件找最近创建的一条 */\nasync function queryMatchingLinkageDetail(\n  source: {\n    linkage: DefaultLinkageConfig;\n    definitionId: number;\n    sourceItem: FormDesignerDisplayFieldItem;\n  },\n  ctxBase: Omit<SelectDataFilterEvalContext, 'detail'>,\n): Promise<Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'> | undefined> {\n  const { linkage, definitionId, sourceItem } = source;\n  const plan = buildLinkageServerQuery({\n    sourceItem,\n    filters: ctxBase.filters,\n    filterMatchMode: ctxBase.matchMode,\n    fieldById: ctxBase.fieldById,\n    fieldByPath: ctxBase.fieldByPath,\n    currentFormModel: ctxBase.currentFormModel,\n    dialogFieldBySchemaId: ctxBase.dialogFieldBySchemaId,\n  });\n  if (plan.kind === 'empty') return undefined;\n  const res = await queryFormInstances({\n    ...plan.query,\n    definition_id: definitionId,\n    system_id: linkage.sourceSystemId,\n    column_id: linkage.sourceColumnId,\n    page: 1,\n    per_page: 1,\n  });\n  const item = res.items?.[0];\n  return item && { root_values: item.root_values ?? {}, subform_values: item.subform_values ?? {} };\n}\n\n/** 查询完成后写回目标字段。keep 表示配置无效或筛选条件已变，不能拿来清空。请求失败会抛出，同样不写回。 */\n"
 },
 {
  "rel": "src/views/form-designer/utils/default-value-runtime-utils.ts",
  "a": "  const matched = findMatchingLinkageDetail(details, ctxBase);\n  if (!matched && !complete) return { action: 'keep' };\n",
  "b": "  let matched: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'> | undefined =\n    findMatchingLinkageDetail(details, ctxBase);\n  if (!matched && !complete) {\n    matched = await queryMatchingLinkageDetail(\n      { linkage, definitionId: resolvedDefId, sourceItem },\n      ctxBase,\n    );\n    if (!filtersStillCurrent()) return { action: 'keep' };\n  }\n"
 },
 {
  "rel": "src/views/form-designer/utils/formula-syntax.test.ts",
  "a": "import { applyDefaultFormulasToRuntimeModel } from './default-value-formula-runtime';\nimport { formulaSyntaxError, listIncompleteDefaultFormulaFields } from './formula-syntax';\n",
  "b": "import {\n  applyDefaultFormulasToRuntimeModel,\n  listDefaultFormulaInputIssues,\n} from './default-value-formula-runtime';\nimport {\n  formulaPlaceholderError,\n  buildDefaultValueFormulaCatalog,\n} from './default-value-formula-catalog';\nimport {\n  formulaFunctionError,\n  formulaSyntaxError,\n  listIncompleteDefaultFormulaFields,\n} from './formula-syntax';\n"
 },
 {
  "rel": "src/views/form-designer/utils/formula-syntax.test.ts",
  "a": "  assert.equal(next.summed, 99);\n});\n",
  "b": "  assert.equal(next.summed, 99);\n});\n\ntest('unknown functions and wrong arguments are caught when the formula is set', () => {\n  for (const ok of [\n    'EDATE([开始日],[有效期（月）])',\n    'IF([类型]=\"甲（乙），丙\",EDATE([开始日],12*[年数]),\"\")',\n    'CONCAT(\"推算(1)\",[开始日])',\n    'DATEDIF([开始日],[结束日],[单位])',\n    '([金额（元）]+1)*2',\n    '',\n  ])\n    assert.equal(formulaFunctionError(ok), '', ok);\n  for (const [bad, hint] of [\n    ['ADDMONTHS([开始日],1)', 'ADDMONTHS'],\n    ['推算([开始日],1)', '推算'],\n    ['DATEDIFF([结束日],[开始日])', 'DATEDIF('],\n    ['EDATE([开始日])', '2 项'],\n    ['EDATE([开始日],)', '2 项'],\n    ['EDATE（[开始日],1）', '英文括号'],\n    ['EDATE([开始日]，1)', '2 项'],\n    ['SUM([甲]，[乙])', '中文逗号'],\n    ['EDATE ([开始日],1)', '空格'],\n    ['DATEDIF([开始日],[结束日],\"W\")', '单位'],\n  ] as const)\n    assert.ok(formulaFunctionError(bad).includes(hint), `${bad} ${formulaFunctionError(bad)}`);\n});\n\ntest('every built-in formula template and function passes the check, placeholders must be replaced', () => {\n  const items = buildDefaultValueFormulaCatalog();\n  const templates = items.filter((item) => item.group === '日期推算');\n  assert.ok(templates.length >= 10);\n  for (const item of templates) {\n    assert.equal(formulaFunctionError(item.insertSnippet), '', item.name);\n    assert.equal(formulaSyntaxError(item.insertSnippet), '', item.name);\n    assert.notEqual(formulaPlaceholderError(item.insertSnippet, []), '', item.name);\n  }\n  assert.equal(formulaPlaceholderError('EDATE([日期],[月数])', ['日期', '月数']), '');\n  for (const item of templates)\n    assert.equal(items.filter((other) => other.name === item.name).length, 1, item.name);\n  for (const item of items)\n    assert.doesNotMatch(formulaFunctionError(item.insertSnippet), /不认识/, item.name);\n});\n\ntest('wrong date or month count is reported and the result stays blank', () => {\n  const text = (id: string, label: string, formula = '') =>\n    field({\n      id,\n      label,\n      type: 'input_text',\n      specialSettings: formula ? { defaultMode: 'formula', defaultFormulaText: formula } : {},\n    });\n  const fields = [\n    text('start', '开始日'),\n    text('months', '月数'),\n    text('due', '到期日', 'EDATE([开始日],[月数])'),\n  ];\n  const run = (model: Record<string, unknown>) => {\n    applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });\n    return [model.due, listDefaultFormulaInputIssues(fields, model).length];\n  };\n  assert.deepEqual(run({ start: '2024-01-31', months: 1 }), ['2024-02-29', 0]);\n  assert.deepEqual(run({ start: '', months: 1, due: '2020-01-01' }), ['', 0]);\n  assert.deepEqual(run({ start: '乱写', months: 1, due: '2020-01-01' }), ['', 1]);\n  assert.deepEqual(run({ start: '2024-01-31', months: '很多', due: '2020-01-01' }), ['', 1]);\n});\n"
 },
 {
  "rel": "src/views/form-designer/utils/formula-syntax.ts",
  "a": "  if (paren > 0) return '公式不完整：括号未闭合。';\n",
  "b": "  if (paren > 0) return '公式不完整：括号未闭合。';\n  return '';\n}\n\n/** 公式程序（cleanNodePreview.ts、服务端 CellFormula.php）认识的全部函数 */\nexport const SUPPORTED_FORMULA_FUNCTIONS: ReadonlySet<string> = new Set(\n  (\n    'SUM AVERAGE PRODUCT MAX MIN COUNT COUNTIF SUMIF LARGE SMALL MOD POWER SQRT LOG INT CEILING CEIL FLOOR ABS ' +\n    'ROUND FIXED RAND RADIANS SIN COS COT ' +\n    'IF IFS AND OR XOR NOT TRUE FALSE ISEMPTY ISNULL HASEMPTYTEXT NUMBERCOMPARE TIMECOMPARE GE GT LT NE EQ ' +\n    'CONCAT CONCATENATE ARRAYGET PINYINHEADCHAR REPLACE REPT RMBFORMAT SEARCH SPLIT MID LEFT RIGHT TEXT TRIM ' +\n    'UUID UPPER LOWER LENGTH LEN VALUE SUBSTRING ' +\n    'DATE DATE_FORMAT DATEDELTA EDATE DATEDIF DAYBEGIN DAYEND DAYS DAYS360 NETWORKDAYS WORKDAY ISOWEEKNUM ' +\n    'WEEKNUM YEARBEGIN YEAREND TIMESTAMP TIMED TIMEH TIMEM TIMES TIME HOUR MINUTE SECOND YEAR MONTH DAY ' +\n    'CASCADEDATEINTERVAL CASCADEDATEINTERVALV2 NOW TODAY SYSTIME'\n  ).split(' '),\n);\n\n/** 少写参数会算不出来的函数：名称 → 参数个数 */\nconst FIXED_ARGUMENTS: Record<string, number> = { EDATE: 2, DATEDIF: 3, DATEDELTA: 2 };\n\n/** 某个左括号里的参数（按顶层逗号分），plain 里引号和引用已经换成等长占位 */\nfunction callArguments(text: string, plain: string, open: number): string[] {\n  const args: string[] = [];\n  let depth = 0;\n  let start = open + 1;\n  for (let i = open; i < plain.length; i += 1) {\n    const ch = plain[i];\n    if (ch === '(') depth += 1;\n    if (ch === ')') depth -= 1;\n    if (depth === 0 || (depth === 1 && ch === ',')) {\n      args.push(text.slice(start, i).trim());\n      start = i + 1;\n    }\n    if (depth === 0) break;\n  }\n  return args;\n}\n\n/**\n * 函数名、中文符号、参数个数不对时返回提示，没有问题返回空串。\n * 只在设置公式时拦：公式程序遇到不认识的函数仍按 0 处理，已经存下来的表单不受影响。\n */\nexport function formulaFunctionError(formulaText: string): string {\n  const text = String(formulaText ?? '');\n  const chars = text.split('');\n  for (const { start, end } of scanFormulaAtoms(text)) chars.fill('~', start, end);\n  const plain = chars.join('');\n\n  let hasCall = false;\n  for (const match of plain.matchAll(/([A-Za-z_\\u4E00-\\u9FFF][\\w\\u4E00-\\u9FFF]*)(\\s*)([(（])/g)) {\n    const [whole, rawName, space, paren] = match;\n    const name = rawName!.toUpperCase();\n    const known = SUPPORTED_FORMULA_FUNCTIONS.has(name);\n    if (paren === '（') {\n      if (known) return `${rawName} 后面请用英文括号 ( )。`;\n    } else {\n      if (name === 'DATEDIFF')\n        return '表单里没有 DATEDIFF，相差几天请写 DATEDIF(开始, 结束, \"D\")。';\n      if (!known) return `不认识「${rawName}」这个函数，请从右侧函数列表里选。`;\n      if (space) return `${rawName} 和括号之间不能有空格。`;\n      hasCall = true;\n      const want = FIXED_ARGUMENTS[name];\n      if (want) {\n        const args = callArguments(text, plain, match.index + whole.length - 1);\n        if (args.length !== want || args.some((arg) => !arg))\n          return `${rawName} 要填 ${want} 项，用英文逗号隔开。`;\n        const unit = args[2];\n        if (name === 'DATEDIF' && unit && /^[\"']/.test(unit) && !/^([\"'])[dmy]\\1$/i.test(unit))\n          return 'DATEDIF 的单位只能是 \"D\"（天）、\"M\"（月）、\"Y\"（年）。';\n      }\n    }\n  }\n  if (hasCall && /[，）]/.test(plain)) return '公式里有中文逗号或中文括号，请改成英文的。';\n"
 },
 {
  "rel": "src/views/form-designer/utils/select-data-runtime-utils.ts",
  "a": "\nexport type SelectDataSortOrder = 'asc' | 'desc';\n",
  "b": "\n/**\n * 关联取数的服务端查询：按同一套过滤条件取最近创建的一条。\n * 源表数据多、最近一页里找不到时用，规则与「选择数据」一致。\n */\nexport function buildLinkageServerQuery(\n  ctx: Omit<\n    Parameters<typeof buildSelectDataServerQuery>[0],\n    'groups' | 'sortField' | 'sortOrder'\n  > & { sourceItem: FormDesignerDisplayFieldItem },\n): SelectDataServerQueryPlan {\n  const { sourceItem, ...rest } = ctx;\n  const label = String(sourceItem.label ?? '');\n  const column = { key: serverFieldKey(sourceItem), label, fieldItem: sourceItem };\n  const subformFieldId = sourceItem.subform_field_id;\n  return buildSelectDataServerQuery({\n    ...rest,\n    groups: [\n      subformFieldId\n        ? { kind: 'subform', label, subformFieldId, columns: [column] }\n        : { kind: 'root', column },\n    ],\n    // 不指定排序字段时，服务端按创建先后倒序\n    sortField: '',\n    sortOrder: 'desc',\n  });\n}\n\nexport type SelectDataSortOrder = 'asc' | 'desc';\n"
 }
];

export default function e1DateFormula({ vueweb, path, patchReplaceAll }) {
  if (!vueweb) return;
  for (const { rel, a, b } of OPS) {
    // 有些改后的文字里还含着改前的片段，加载器只数片段，重跑会插两遍；改后的整段已经在了就跳过
    const file = path.join(vueweb, rel);
    const now = fs.existsSync(file) ? fs.readFileSync(file, "utf8") : "";
    if (now.includes(b)) continue;
    // 这一段后来又被 e1-formula-fix 改过，整段对不上；认里面的特征行，免得重跑时再插一遍
    const mark = "export const SUPPORTED_FORMULA_FUNCTIONS";
    if (b.includes(mark) && now.includes(mark)) continue;
    patchReplaceAll({ file: path.join(vueweb, rel), marker: b, search: a, replacement: b, expect: 1 });
  }
}
