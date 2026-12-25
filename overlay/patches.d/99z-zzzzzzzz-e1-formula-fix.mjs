/**
 * 分文件补丁 · 公式引擎修复（2026-12-23）：函数后面接加减乘除或比较时不再丢掉后半截；数字参数里可以再套函数；
 * 不支持的 & 给出明确提示。由 mkfix.py 按差异生成，幂等，必须排在 e1-date-formula 之后。
 * 手机端同一套引擎由 mobile-h5/cli/gen-pc-engine.mjs 生成；服务端是 overlay/newcube/services/forms-service/app/Jdy2Formula/CellFormula.php。
 */
const OPS = [
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "\nfunction balancedInner(expr: string, funcName: string): string {\n",
  "b": "\n/** 数字参数：里面有函数时按完整公式算，如 INT(SUM([甲],1)/3)；没有函数的算法不变 */\nfunction evalNumericArg(expr: string, row: Record<string, unknown>): number {\n  return /[A-Za-z_]\\w*\\(/.test(expr.replace(/\\[[^\\]]*\\]/g, ''))\n    ? evaluateNumericExpr(expr, row)\n    : evalNumeric(expr, row);\n}\n\n/** 最外层（引号、[字段]、括号里面都不算）有没有函数、有没有比较；& 不分层 */\nfunction scanFormula(s: string): { call: boolean; compare: boolean; ampersand: boolean } {\n  const found = { call: false, compare: false, ampersand: false };\n  let depth = 0;\n  for (let i = 0; i < s.length; i++) {\n    const c = s[i];\n    if (c === \"'\" || c === '\"') {\n      for (i++; i < s.length && !(s[i] === c && s[i - 1] !== '\\\\'); i++);\n    } else if (c === '[') {\n      const close = s.indexOf(']', i);\n      if (close > 0) i = close;\n    } else if (c === '(') {\n      if (depth === 0 && i > 0 && /\\w/.test(s[i - 1])) found.call = true;\n      depth++;\n    } else if (c === ')') depth = Math.max(0, depth - 1);\n    else if (c === '&') found.ampersand = true;\n    else if (depth === 0 && (c === '>' || c === '<' || c === '=')) found.compare = true;\n  }\n  return found;\n}\n\n/** 有函数参与的比较，如 SUM([甲],1)>3：当结果用时是「是 / 否」 */\nfunction isCallComparison(t: string): boolean {\n  if (!['>', '<', '='].some((op) => findTopLevelOp(t, op) !== null)) return false;\n  const found = scanFormula(t);\n  return found.call && found.compare;\n}\n\n/** 刚算过的开头那个函数，紧接着算整段时直接用，不重复算 */\nlet leading: { text: string; row: Record<string, unknown>; value: unknown } | null = null;\n\n/**\n * 以函数开头、后面还接着东西的一段，如 ROUND([甲]/3,0)+1、SUM([甲],1)>3：要整段一起算，不能只算开头那个函数。\n * 开头的函数算出来是文字或日期（不是数字）时，加减乘除没有意义，仍按原来的办法处理。\n */\nfunction continuesAfterCall(t: string, row: Record<string, unknown>): boolean {\n  if (!/^[A-Za-z_]\\w*\\(/.test(t)) return false;\n  if (isCallComparison(t)) return true;\n  const follows = (ops: string) => {\n    const at = findLastTopLevelBinaryChar(t, ops);\n    return at !== null && at < t.length - 1;\n  };\n  if (!follows('+-') && !follows('*/')) return false;\n  let depth = 0;\n  let end = t.indexOf('(');\n  for (; end < t.length; end++) {\n    if (t[end] === '(') depth++;\n    else if (t[end] === ')' && --depth === 0) break;\n  }\n  const text = t.slice(0, end + 1);\n  const value = evaluateFormulaAtomic(text, row);\n  if (typeof value === 'string' && value.trim() !== '' && !isNumberText(value)) return false;\n  leading = { text, row, value };\n  return true;\n}\n\nfunction isNumberText(value: string): boolean {\n  const s = value.trim().replace(/,/g, '');\n  return Number.isFinite(Number(s.replace(/\\s*[%％]$/, '') || 'x'));\n}\n\nfunction balancedInner(expr: string, funcName: string): string {\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(balancedInner(expr, 'NUMBERCOMPARE'));\n  const a = evalNumeric((parts[0] ?? '0').trim(), row);\n  const b = evalNumeric((parts[1] ?? '0').trim(), row);\n  return a > b;\n",
  "b": "  const parts = splitTopLevelComma(balancedInner(expr, 'NUMBERCOMPARE'));\n  const a = evalNumericArg((parts[0] ?? '0').trim(), row);\n  const b = evalNumericArg((parts[1] ?? '0').trim(), row);\n  return a > b;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    const inner = balancedInner(t, 'ISEMPTY').trim();\n    return isLogicEmptyValue(evalGeneric(inner, row));\n  }\n",
  "b": "    const inner = balancedInner(t, 'ISEMPTY').trim();\n    return isLogicEmptyValue(evalLeadingCall(inner, row));\n  }\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    const inner = balancedInner(t, 'ISNULL').trim();\n    const v = evalGeneric(inner, row);\n    return v === null || v === undefined;\n",
  "b": "    const inner = balancedInner(t, 'ISNULL').trim();\n    const v = evalLeadingCall(inner, row);\n    return v === null || v === undefined;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const raw = evalStringy((parts[0] ?? '').trim(), row);\n  const idx = Math.max(1, Math.round(evalNumeric((parts[1] ?? '1').trim(), row)));\n  try {\n",
  "b": "  const raw = evalStringy((parts[0] ?? '').trim(), row);\n  const idx = Math.max(1, Math.round(evalNumericArg((parts[1] ?? '1').trim(), row)));\n  try {\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  let start = Math.round(evalNumeric((parts[1] ?? '1').trim(), row));\n  const lenPart = parts[2];\n",
  "b": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  let start = Math.round(evalNumericArg((parts[1] ?? '1').trim(), row));\n  const lenPart = parts[2];\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  if (lenPart === undefined) return s.slice(start);\n  const len = Math.max(0, Math.round(evalNumeric(lenPart.trim(), row)));\n  return s.slice(start, start + len);\n",
  "b": "  if (lenPart === undefined) return s.slice(start);\n  const len = Math.max(0, Math.round(evalNumericArg(lenPart.trim(), row)));\n  return s.slice(start, start + len);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(balancedInner(expr, 'LEFT'));\n  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const n = Math.max(0, Math.round(evalNumeric((parts[1] ?? '0').trim(), row)));\n  const seg = Array.from(s);\n  return seg.slice(0, n).join('');\n",
  "b": "  const parts = splitTopLevelComma(balancedInner(expr, 'LEFT'));\n  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const n = Math.max(0, Math.round(evalNumericArg((parts[1] ?? '0').trim(), row)));\n  const seg = Array.from(s);\n  return seg.slice(0, n).join('');\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(balancedInner(expr, 'RIGHT'));\n  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const n = Math.max(0, Math.round(evalNumeric((parts[1] ?? '0').trim(), row)));\n  const seg = Array.from(s);\n  return seg.slice(Math.max(0, seg.length - n)).join('');\n",
  "b": "  const parts = splitTopLevelComma(balancedInner(expr, 'RIGHT'));\n  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const n = Math.max(0, Math.round(evalNumericArg((parts[1] ?? '0').trim(), row)));\n  const seg = Array.from(s);\n  return seg.slice(Math.max(0, seg.length - n)).join('');\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const start1 = Math.max(1, Math.round(evalNumeric((parts[1] ?? '1').trim(), row)));\n  const n = Math.max(0, Math.round(evalNumeric((parts[2] ?? '0').trim(), row)));\n  const newText = evalStringy((parts[3] ?? '').trim(), row);\n",
  "b": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  const start1 = Math.max(1, Math.round(evalNumericArg((parts[1] ?? '1').trim(), row)));\n  const n = Math.max(0, Math.round(evalNumericArg((parts[2] ?? '0').trim(), row)));\n  const newText = evalStringy((parts[3] ?? '').trim(), row);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  let n = Math.floor(evalNumeric((parts[1] ?? '0').trim(), row));\n  n = Math.max(0, Math.min(2000, n));\n",
  "b": "  const s = evalStringy((parts[0] ?? '').trim(), row);\n  let n = Math.floor(evalNumericArg((parts[1] ?? '0').trim(), row));\n  n = Math.max(0, Math.min(2000, n));\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "function evalRmbFormatExpr(expr: string, row: Record<string, unknown>): string {\n  const n = evalNumeric(balancedInner(expr, 'RMBFORMAT'), row);\n  try {\n",
  "b": "function evalRmbFormatExpr(expr: string, row: Record<string, unknown>): string {\n  const n = evalNumericArg(balancedInner(expr, 'RMBFORMAT'), row);\n  try {\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const start1 =\n    parts[2] !== undefined ? Math.max(1, Math.round(evalNumeric(parts[2].trim(), row))) : 1;\n  const start0 = start1 - 1;\n",
  "b": "  const start1 =\n    parts[2] !== undefined ? Math.max(1, Math.round(evalNumericArg(parts[2].trim(), row))) : 1;\n  const start0 = start1 - 1;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const start = parseToDate(evalStringy((parts[0] ?? '').trim(), row));\n  const num = Math.round(evalNumeric((parts[1] ?? '0').trim(), row));\n  if (!start) return '';\n",
  "b": "  const start = parseToDate(evalStringy((parts[0] ?? '').trim(), row));\n  const num = Math.round(evalNumericArg((parts[1] ?? '0').trim(), row));\n  if (!start) return '';\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    if (!d) return '';\n    const delta = Math.round(evalNumeric((parts[1] ?? '0').trim(), row));\n    const nd = new Date(d.getTime() + delta * 86400000);\n",
  "b": "    if (!d) return '';\n    const delta = Math.round(evalNumericArg((parts[1] ?? '0').trim(), row));\n    const nd = new Date(d.getTime() + delta * 86400000);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    const parts = splitTopLevelComma(balancedInner(t, 'TIME'));\n    const h = Math.floor(evalNumeric((parts[0] ?? '0').trim(), row));\n    const m = Math.floor(evalNumeric((parts[1] ?? '0').trim(), row));\n    const s = Math.floor(evalNumeric((parts[2] ?? '0').trim(), row));\n    const sec = h * 3600 + m * 60 + s;\n",
  "b": "    const parts = splitTopLevelComma(balancedInner(t, 'TIME'));\n    const h = Math.floor(evalNumericArg((parts[0] ?? '0').trim(), row));\n    const m = Math.floor(evalNumericArg((parts[1] ?? '0').trim(), row));\n    const s = Math.floor(evalNumericArg((parts[2] ?? '0').trim(), row));\n    const sec = h * 3600 + m * 60 + s;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  if (!t) return '';\n  const up = t.toUpperCase();\n",
  "b": "  if (!t) return '';\n  if (continuesAfterCall(t, row)) return String(evaluateWithArithmetic(t, row));\n  const up = t.toUpperCase();\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumeric((parts[0] ?? '0').trim(), row);\n  if (parts.length < 2) return Math.ceil(x);\n  const sig = evalNumeric((parts[1] ?? '1').trim(), row);\n  if (!Number.isFinite(sig) || sig === 0) return Math.ceil(x);\n",
  "b": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumericArg((parts[0] ?? '0').trim(), row);\n  if (parts.length < 2) return Math.ceil(x);\n  const sig = evalNumericArg((parts[1] ?? '1').trim(), row);\n  if (!Number.isFinite(sig) || sig === 0) return Math.ceil(x);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumeric((parts[0] ?? '0').trim(), row);\n  const dec = Math.max(0, Math.min(20, Math.round(evalNumeric((parts[1] ?? '2').trim(), row))));\n  if (!Number.isFinite(x)) return Number(0).toFixed(dec);\n",
  "b": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumericArg((parts[0] ?? '0').trim(), row);\n  const dec = Math.max(0, Math.min(20, Math.round(evalNumericArg((parts[1] ?? '2').trim(), row))));\n  if (!Number.isFinite(x)) return Number(0).toFixed(dec);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumeric((parts[0] ?? '0').trim(), row);\n  if (x <= 0 || !Number.isFinite(x)) return 0;\n  if (parts.length < 2) return Math.log10(x);\n  const base = evalNumeric((parts[1] ?? '10').trim(), row);\n  if (base <= 0 || base === 1 || !Number.isFinite(base)) return 0;\n",
  "b": "  const parts = splitTopLevelComma(inner);\n  const x = evalNumericArg((parts[0] ?? '0').trim(), row);\n  if (x <= 0 || !Number.isFinite(x)) return 0;\n  if (parts.length < 2) return Math.log10(x);\n  const base = evalNumericArg((parts[1] ?? '10').trim(), row);\n  if (base <= 0 || base === 1 || !Number.isFinite(base)) return 0;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    return excelMod(\n      evalNumeric((parts[0] ?? '0').trim(), row),\n      evalNumeric((parts[1] ?? '1').trim(), row),\n    );\n",
  "b": "    return excelMod(\n      evalNumericArg((parts[0] ?? '0').trim(), row),\n      evalNumericArg((parts[1] ?? '1').trim(), row),\n    );\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    const parts = splitTopLevelComma(balancedInner(t, 'POWER'));\n    return evalNumeric((parts[0] ?? '0').trim(), row) ** evalNumeric((parts[1] ?? '1').trim(), row);\n  }\n  if (up.startsWith('SQRT(')) {\n    const x = evalNumeric(balancedInner(t, 'SQRT'), row);\n    return x < 0 || !Number.isFinite(x) ? 0 : Math.sqrt(x);\n",
  "b": "    const parts = splitTopLevelComma(balancedInner(t, 'POWER'));\n    return evalNumericArg((parts[0] ?? '0').trim(), row) ** evalNumericArg((parts[1] ?? '1').trim(), row);\n  }\n  if (up.startsWith('SQRT(')) {\n    const x = evalNumericArg(balancedInner(t, 'SQRT'), row);\n    return x < 0 || !Number.isFinite(x) ? 0 : Math.sqrt(x);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  if (up.startsWith('LOG(')) return evalLog(t, row);\n  if (up.startsWith('INT(')) return Math.floor(evalNumeric(balancedInner(t, 'INT'), row));\n  if (up.startsWith('CEILING(')) return evalCeiling(t, row);\n",
  "b": "  if (up.startsWith('LOG(')) return evalLog(t, row);\n  if (up.startsWith('INT(')) return Math.floor(evalNumericArg(balancedInner(t, 'INT'), row));\n  if (up.startsWith('CEILING(')) return evalCeiling(t, row);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  if (up.startsWith('RADIANS('))\n    return (evalNumeric(balancedInner(t, 'RADIANS'), row) * Math.PI) / 180;\n  if (up.startsWith('COS(')) return Math.cos(evalNumeric(balancedInner(t, 'COS'), row));\n  if (up.startsWith('SIN(')) return Math.sin(evalNumeric(balancedInner(t, 'SIN'), row));\n  if (up.startsWith('COT(')) {\n    const x = evalNumeric(balancedInner(t, 'COT'), row);\n    const tan = Math.tan(x);\n",
  "b": "  if (up.startsWith('RADIANS('))\n    return (evalNumericArg(balancedInner(t, 'RADIANS'), row) * Math.PI) / 180;\n  if (up.startsWith('COS(')) return Math.cos(evalNumericArg(balancedInner(t, 'COS'), row));\n  if (up.startsWith('SIN(')) return Math.sin(evalNumericArg(balancedInner(t, 'SIN'), row));\n  if (up.startsWith('COT(')) {\n    const x = evalNumericArg(balancedInner(t, 'COT'), row);\n    const tan = Math.tan(x);\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const t = expr.trim();\n  if (!t) return null;\n",
  "b": "  const t = expr.trim();\n  return continuesAfterCall(t, row) ? evaluateWithArithmetic(t, row) : evalLeadingCall(t, row);\n}\n\n/** 只看开头那个函数。ISEMPTY / ISNULL 判断的是它有没有值，后面接的加减乘除不参与 */\nfunction evalLeadingCall(t: string, row: Record<string, unknown>): unknown {\n  if (!t) return null;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "  const t = expr.trim();\n  if (t.startsWith('-') && t.length > 1 && findLastTopLevelBinaryChar(t, '+-') === null) {\n",
  "b": "  const t = expr.trim();\n  if (isCallComparison(t)) return evalConditionOrNumeric(t, row);\n  if (t.startsWith('-') && t.length > 1 && findLastTopLevelBinaryChar(t, '+-') === null) {\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "function evaluateFormulaAtomic(expr: string, row: Record<string, unknown>): unknown {\n  const up = expr.toUpperCase();\n",
  "b": "function evaluateFormulaAtomic(expr: string, row: Record<string, unknown>): unknown {\n  const known = leading;\n  leading = null;\n  if (known && known.text === expr && known.row === row) return known.value;\n  const up = expr.toUpperCase();\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.ts",
  "a": "    return expr;\n  }\n",
  "b": "    return expr;\n  }\n  if (expr.includes('&') && !isPlainTextLiteral(expr) && scanFormula(expr).ampersand) {\n    inputIssues?.push('公式里不支持用 & 连接文字，请改用 CONCAT。');\n    return '';\n  }\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/form-designer/utils/formula-syntax.ts",
  "a": "\n  let hasCall = false;\n",
  "b": "\n  if (plain.includes('&')) return '公式里不支持用 & 连接文字，请改用 CONCAT。';\n\n  let hasCall = false;\n"
 },
 {
  "root": "vueweb",
  "rel": "src/views/basic-settings/data-factory/constants/formulaFunctionCatalog.ts",
  "a": "export function describeUnsupportedDataFactoryFunctions(expression: string): string {\n  const names = findUnsupportedDataFactoryFunctions(expression);\n",
  "b": "export function describeUnsupportedDataFactoryFunctions(expression: string): string {\n  const plain = String(expression ?? '').replace(\n    /\\[[^\\]]*\\]|\"(?:[^\"\\\\]|\\\\.)*\"|'(?:[^'\\\\]|\\\\.)*'/g,\n    ' ',\n  );\n  if (plain.includes('&')) return '公式里不支持用 & 连接文字，请改用 CONCAT。';\n  const names = findUnsupportedDataFactoryFunctions(expression);\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "\n    private int $pos = 0;\n",
  "b": "\n    /** @var array{0: string, 1: array<string, mixed>, 2: mixed}|null 刚算过的开头那个函数，紧接着算整段时直接用，不重复算 */\n    private ?array $leading = null;\n\n    private int $pos = 0;\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "\n        return $this->evaluateWithArithmetic($expr, $row);\n    }\n",
  "b": "\n        if (self::usesAmpersand($expr) && ! $this->isPlainTextLiteral($expr)) {\n            return ''; // 保存、发布、运行前都会提示；这里和表单一样留空，不算出错数\n        }\n\n        return $this->evaluateWithArithmetic($expr, $row);\n    }\n\n    /** 公式里用了 & 连接文字（引号和 [字段] 里的不算） */\n    public static function usesAmpersand(string $expression): bool\n    {\n        return str_contains($expression, '&') && self::scanFormula($expression)['ampersand'];\n    }\n\n    /**\n     * 最外层（引号、[字段]、括号里面都不算）有没有函数、有没有比较；& 不分层\n     *\n     * @return array{call: bool, compare: bool, ampersand: bool}\n     */\n    private static function scanFormula(string $s): array\n    {\n        $found = ['call' => false, 'compare' => false, 'ampersand' => false];\n        $depth = 0;\n        $n = strlen($s);\n        for ($i = 0; $i < $n; $i++) {\n            $c = $s[$i];\n            if ($c === \"'\" || $c === '\"') {\n                for ($i++; $i < $n && ! ($s[$i] === $c && $s[$i - 1] !== '\\\\'); $i++);\n            } elseif ($c === '[') {\n                $i = strpos($s, ']', $i) ?: $i;\n            } elseif ($c === '(') {\n                $found['call'] = $found['call'] || ($depth === 0 && $i > 0 && preg_match('/\\w/', $s[$i - 1]) === 1);\n                $depth++;\n            } elseif ($c === ')') {\n                $depth = max(0, $depth - 1);\n            } elseif ($c === '&') {\n                $found['ampersand'] = true;\n            } elseif ($depth === 0 && ($c === '>' || $c === '<' || $c === '=')) {\n                $found['compare'] = true;\n            }\n        }\n\n        return $found;\n    }\n\n    /** 有函数参与的比较，如 SUM([甲],1)>3：当结果用时是「是 / 否」 */\n    private function isCallComparison(string $t): bool\n    {\n        if ($this->findTopLevelOp($t, '>') === null && $this->findTopLevelOp($t, '<') === null && $this->findTopLevelOp($t, '=') === null) {\n            return false;\n        }\n        $found = self::scanFormula($t);\n\n        return $found['call'] && $found['compare'];\n    }\n\n    /**\n     * 以函数开头、后面还接着东西的一段，如 ROUND([甲]/3,0)+1、SUM([甲],1)>3：要整段一起算，不能只算开头那个函数。\n     * 开头的函数算出来是文字或日期（不是数字）时，加减乘除没有意义，仍按原来的办法处理。\n     */\n    private function continuesAfterCall(string $t, array $row): bool\n    {\n        if (preg_match('/^[A-Za-z_]\\w*\\(/', $t) !== 1 || strpbrk($t, '+-*/<>=') === false) {\n            return false;\n        }\n        if ($this->isCallComparison($t)) {\n            return true;\n        }\n        $last = strlen($t) - 1;\n        if (($this->findLastTopLevelBinaryChar($t, '+-') ?? $last) >= $last && ($this->findLastTopLevelBinaryChar($t, '*/') ?? $last) >= $last) {\n            return false;\n        }\n        $text = $this->leadingCallText($t);\n        $value = $this->evaluateAtomic($text, $row);\n        if (is_string($value) && trim($value) !== '' && ! is_numeric(str_replace(',', '', (string) preg_replace('/\\s*[%％]$/u', '', trim($value))))) {\n            return false;\n        }\n        $this->leading = [$text, $row, $value];\n\n        return true;\n    }\n\n    /** 开头那个函数，到它自己的右括号为止 */\n    private function leadingCallText(string $t): string\n    {\n        $depth = 0;\n        for ($end = (int) strpos($t, '('), $last = strlen($t) - 1; $end < $last; $end++) {\n            $depth += $t[$end] === '(' ? 1 : ($t[$end] === ')' ? -1 : 0);\n            if ($depth === 0) {\n                break;\n            }\n        }\n\n        return substr($t, 0, $end + 1);\n    }\n\n    /** 数字参数：里面有函数时按完整公式算，如 INT(SUM([甲],1)/3)；没有函数的算法不变 */\n    private function evalNumericArg(string $expr, array $row): float\n    {\n        return preg_match('/[A-Za-z_]\\w*\\(/', (string) preg_replace('/\\[[^\\]]*\\]/', '', $expr)) === 1\n            ? $this->evaluateNumericExpr($expr, $row)\n            : $this->evalNumeric($expr, $row);\n    }\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $t = trim($expr);\n        if ($t !== '' && $t[0] === '-' && strlen($t) > 1 && $this->findLastTopLevelBinaryChar($t, '+-') === null) {\n",
  "b": "        $t = trim($expr);\n        if ($this->isCallComparison($t)) {\n            return $this->evalConditionOrNumeric($t, $row);\n        }\n        if ($t !== '' && $t[0] === '-' && strlen($t) > 1 && $this->findLastTopLevelBinaryChar($t, '+-') === null) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $expr = trim($expr);\n        if ($expr === '') {\n",
  "b": "        $expr = trim($expr);\n        [$known, $this->leading] = [$this->leading, null];\n        if ($known !== null && $known[0] === $expr && $known[1] === $row) {\n            return $known[2];\n        }\n        if ($expr === '') {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "                $a = trim($inner());\n                $v = preg_match('/^\\[[^\\]]+\\]$/', $a) ? $this->rowGet($row, trim($a, '[]')) : $str($a);\n\n",
  "b": "                $a = trim($inner());\n                $v = preg_match('/^\\[[^\\]]+\\]$/', $a) ? $this->rowGet($row, trim($a, '[]')) : ($a === '' ? '' : $this->evalLeadingText(preg_match('/^[A-Za-z_]\\w*\\(/', $a) === 1 ? $this->leadingCallText($a) : $a, $row));\n\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "            return null;\n        }\n        $up = strtoupper($t);\n        if (str_starts_with($up, 'CONCAT(')) {\n",
  "b": "            return null;\n        }\n        if ($this->continuesAfterCall($t, $row)) {\n            return $this->evaluateWithArithmetic($t, $row);\n        }\n        $up = strtoupper($t);\n        if (str_starts_with($up, 'CONCAT(')) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        }\n        if (preg_match('/\\[[^\\]]+\\]/', $t) || preg_match('/^[\\d.+\\-*/()\\s]+$/', $t)) {\n            return $this->evaluate($t, $row);\n",
  "b": "        }\n        if (preg_match('/\\[[^\\]]+\\]/', $t) || preg_match('#^[\\d.+\\-*/()\\s]+$#', $t)) {\n            return $this->evaluate($t, $row);\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "            return '';\n        }\n        $up = strtoupper($t);\n        if (str_starts_with($up, 'CONCAT(')) {\n",
  "b": "            return '';\n        }\n        if ($this->continuesAfterCall($t, $row)) {\n            return $this->resultText($this->evaluateWithArithmetic($t, $row));\n        }\n\n        return $this->evalLeadingText($t, $row);\n    }\n\n    private function resultText(mixed $v): string\n    {\n        return is_bool($v) ? ($v ? 'true' : 'false') : ($v === -0.0 ? '0' : (string) $v);\n    }\n\n    /** 只看开头那个函数。ISEMPTY 判断的是它有没有值，后面接的加减乘除不参与 */\n    private function evalLeadingText(string $t, array $row): string\n    {\n        $up = strtoupper($t);\n        if (str_starts_with($up, 'CONCAT(')) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "\n        return (string) $this->evaluate($t, $row);\n    }\n",
  "b": "\n        return $this->resultText($this->evaluate($t, $row));\n    }\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        if (str_starts_with($up, 'SQRT(')) {\n            $x = $this->evalNumeric($this->balancedInner($t, 'SQRT'), $row);\n\n",
  "b": "        if (str_starts_with($up, 'SQRT(')) {\n            $x = $this->evalNumericArg($this->balancedInner($t, 'SQRT'), $row);\n\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        if (str_starts_with($up, 'INT(')) {\n            return (float) (int) floor($this->evalNumeric($this->balancedInner($t, 'INT'), $row));\n        }\n",
  "b": "        if (str_starts_with($up, 'INT(')) {\n            return (float) (int) floor($this->evalNumericArg($this->balancedInner($t, 'INT'), $row));\n        }\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        if (str_starts_with($up, 'RADIANS(')) {\n            return deg2rad($this->evalNumeric($this->balancedInner($t, 'RADIANS'), $row));\n        }\n        if (str_starts_with($up, 'COS(')) {\n            return cos($this->evalNumeric($this->balancedInner($t, 'COS'), $row));\n        }\n        if (str_starts_with($up, 'SIN(')) {\n            return sin($this->evalNumeric($this->balancedInner($t, 'SIN'), $row));\n        }\n        if (str_starts_with($up, 'COT(')) {\n            $x = $this->evalNumeric($this->balancedInner($t, 'COT'), $row);\n            $tan = tan($x);\n",
  "b": "        if (str_starts_with($up, 'RADIANS(')) {\n            return deg2rad($this->evalNumericArg($this->balancedInner($t, 'RADIANS'), $row));\n        }\n        if (str_starts_with($up, 'COS(')) {\n            return cos($this->evalNumericArg($this->balancedInner($t, 'COS'), $row));\n        }\n        if (str_starts_with($up, 'SIN(')) {\n            return sin($this->evalNumericArg($this->balancedInner($t, 'SIN'), $row));\n        }\n        if (str_starts_with($up, 'COT(')) {\n            $x = $this->evalNumericArg($this->balancedInner($t, 'COT'), $row);\n            $tan = tan($x);\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        }\n        $k = max(1, (int) round($this->evalNumeric(trim($parts[count($parts) - 1]), $row)));\n        $vals = [];\n        for ($i = 0; $i < count($parts) - 1; $i++) {\n            $x = $this->evalNumeric(trim($parts[$i]), $row);\n            if (is_finite($x)) {\n",
  "b": "        }\n        $k = max(1, (int) round($this->evalNumericArg(trim($parts[count($parts) - 1]), $row)));\n        $vals = [];\n        for ($i = 0; $i < count($parts) - 1; $i++) {\n            $x = $this->evalNumericArg(trim($parts[$i]), $row);\n            if (is_finite($x)) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        return $this->excelMod(\n            $this->evalNumeric(trim($parts[0] ?? '0'), $row),\n            $this->evalNumeric(trim($parts[1] ?? '1'), $row)\n        );\n",
  "b": "        return $this->excelMod(\n            $this->evalNumericArg(trim($parts[0] ?? '0'), $row),\n            $this->evalNumericArg(trim($parts[1] ?? '1'), $row)\n        );\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'POWER'));\n        $a = $this->evalNumeric(trim($parts[0] ?? '0'), $row);\n        $b = $this->evalNumeric(trim($parts[1] ?? '1'), $row);\n\n",
  "b": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'POWER'));\n        $a = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);\n        $b = $this->evalNumericArg(trim($parts[1] ?? '1'), $row);\n\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'LOG'));\n        $x = $this->evalNumeric(trim($parts[0] ?? '0'), $row);\n        if ($x <= 0.0 || ! is_finite($x)) {\n",
  "b": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'LOG'));\n        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);\n        if ($x <= 0.0 || ! is_finite($x)) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        }\n        $base = $this->evalNumeric(trim($parts[1]), $row);\n        if ($base <= 0.0 || $base == 1.0 || ! is_finite($base)) {\n",
  "b": "        }\n        $base = $this->evalNumericArg(trim($parts[1]), $row);\n        if ($base <= 0.0 || $base == 1.0 || ! is_finite($base)) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'CEILING'));\n        $x = $this->evalNumeric(trim($parts[0] ?? '0'), $row);\n        if (count($parts) < 2) {\n",
  "b": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'CEILING'));\n        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);\n        if (count($parts) < 2) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        }\n        $sig = $this->evalNumeric(trim($parts[1] ?? '1'), $row);\n        if (! is_finite($sig) || $sig == 0.0) {\n",
  "b": "        }\n        $sig = $this->evalNumericArg(trim($parts[1] ?? '1'), $row);\n        if (! is_finite($sig) || $sig == 0.0) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaEvaluator.php",
  "a": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'FIXED'));\n        $x = $this->evalNumeric(trim($parts[0] ?? '0'), $row);\n        $dec = max(0, min(20, (int) round($this->evalNumeric(trim($parts[1] ?? '2'), $row))));\n        if (! is_finite($x)) {\n",
  "b": "        $parts = $this->splitTopLevelComma($this->balancedInner($expr, 'FIXED'));\n        $x = $this->evalNumericArg(trim($parts[0] ?? '0'), $row);\n        $dec = max(0, min(20, (int) round($this->evalNumericArg(trim($parts[1] ?? '2'), $row))));\n        if (! is_finite($x)) {\n"
 },
 {
  "root": "newcube",
  "rel": "services/datafactory-service/app/Services/Flow/CleanFormulaReferenceValidator.php",
  "a": "            $errors[] = $this->functionIssue($nodeName, $nodeId, $formulaField, $fn);\n        }\n",
  "b": "            $errors[] = $this->functionIssue($nodeName, $nodeId, $formulaField, $fn);\n        }\n\n        if (CleanFormulaEvaluator::usesAmpersand($expression)) {\n            $errors[] = [\n                'node_id' => $nodeId,\n                'node_name' => $nodeName,\n                'formula_field' => $formulaField,\n                'invalid_field' => '&',\n                'message' => '节点「'.$nodeName.'」的公式字段「'.$formulaField.'」：公式里不支持用 & 连接文字，请改用 CONCAT。',\n            ];\n        }\n"
 }
];
const NEW_FILE = {"rel": "src/views/basic-settings/data-factory/utils/cleanNodePreview.formula.test.ts", "content": "import { describe, expect, it } from 'vitest';\nimport { formulaFunctionError } from '@/views/form-designer/utils/formula-syntax';\nimport { describeUnsupportedDataFactoryFunctions } from '../constants/formulaFunctionCatalog';\nimport { collectFormulaInputIssues, evaluateFormula } from './cleanNodePreview';\n\n/** 手算好的结果，和服务端 tests/Fixtures/formula-hand-cases.json 是同一份 */\n// prettier-ignore\nconst CASES: [string, unknown][] = [\n  [\"ROUND([甲]/3,0)+1\", 3],\n  [\"IF([甲]>1,ROUND([甲]/3,0)+1,0)\", 3],\n  [\"IF([甲]>1,ROUND([甲]/3,0)-1,0)\", 1],\n  [\"IF([甲]>1,ROUND([甲]/3,0)*3,0)\", 6],\n  [\"IF([甲]>1,ROUND([甲]/3,0)/2,0)\", 1],\n  [\"IF([甲]>1,ROUND([甲]/3,0)-1-SUM([乙],1),0)\", -2],\n  [\"IF([甲]>1,IF([乙]>1,SUM([甲],1)/2,0)+3,0)\", 7],\n  [\"IFS([甲]>1,MAX([甲],[乙])*2+1,[甲]<=1,0)\", 15],\n  [\"CONCAT(\\\"共\\\",SUM([甲],1)*2)\", \"共16\"],\n  [\"CONCAT(LEFT(\\\"ab\\\",1),\\\"-\\\",LEN(\\\"ab\\\")-1)\", \"a-1\"],\n  [\"IF([甲]>1,IF(ISEMPTY([空]),0,[空])+2,9)\", 2],\n  [\"IF([甲]>1,IF(ISEMPTY([乙]),0,[乙])+2,9)\", 4],\n  [\"MOD(SUM([甲],1),3)\", 2],\n  [\"MOD([甲],SUM([乙],1))\", 1],\n  [\"INT(SUM([甲],1)/3)\", 2],\n  [\"INT(ROUND([甲]/2,1))\", 3],\n  [\"INT(ABS(-7)/2)\", 3],\n  [\"POWER(SUM([乙],1),2)\", 9],\n  [\"SQRT(SUM([甲],2))\", 3],\n  [\"LOG(SUM([甲],3),10)\", 1],\n  [\"CEILING(SUM([甲],1),5)\", 10],\n  [\"FIXED(SUM([甲],1)/3,1)\", \"2.7\"],\n  [\"LARGE(SUM([甲],1),[乙],1)\", 8],\n  [\"SMALL(SUM([甲],1),[乙],1)\", 2],\n  [\"INT(IF([甲]>1,7.9,0))\", 7],\n  [\"INT([甲]/2)\", 3],\n  [\"LEFT(\\\"abcdef\\\",LEN(\\\"xyz\\\"))\", \"abc\"],\n  [\"MID(\\\"abcdef\\\",LEN(\\\"x\\\")+1,LEN(\\\"xyz\\\")-1)\", \"bc\"],\n  [\"SUM([甲],1)>3\", true],\n  [\"SUM([甲],1)>30\", false],\n  [\"SUM([甲],1)>=8\", true],\n  [\"SUM([甲],1)<8\", false],\n  [\"SUM([甲],1)<=8\", true],\n  [\"SUM([甲],1)=8\", true],\n  [\"SUM([甲],1)==8\", true],\n  [\"SUM([甲],1)!=8\", false],\n  [\"SUM([甲],1)<>8\", false],\n  [\"IF([甲]>1,SUM([甲],1)>3,0)\", true],\n  [\"1+SUM([甲],1)>8\", true],\n  [\"3<SUM([甲],1)\", true],\n  [\"(SUM([甲],1)>3)\", true],\n  [\"IF([甲]>1,SUM([甲],1)+1>9,0)\", false],\n  [\"CONCAT(\\\"结果\\\",SUM([甲],1)>3)\", \"结果true\"],\n  [\"IF(SUM([甲],1)>3,\\\"大\\\",\\\"小\\\")\", \"大\"],\n  [\"LEFT(\\\"abc\\\",1)=\\\"a\\\"\", true],\n  [\"AND(SUM([甲],1)>3,[乙]>1)\", true],\n  [\"LEFT(\\\"abc\\\",1)&\\\"x\\\"\", \"\"],\n  [\"[甲]&[乙]\", \"\"],\n  [\"CONCAT(\\\"a&b\\\",[甲])\", \"a&b7\"],\n  [\"CONCAT([a&b],1)\", \"91\"],\n  [\"CONCAT(\\\"a\\\")+\", \"a\"],\n  [\"IF([甲]>1,CONCAT(\\\"a\\\")+,0)\", \"a\"],\n  [\"IF([甲]>1,CONCAT(\\\"张三\\\",\\\"\\\")+\\\"级\\\",0)\", \"张三\"],\n  [\"ISEMPTY(TRIM([空])-1)\", true],\n  [\"SUM([甲>乙],1)+1\", 6],\n  [\"IF([甲]>1,SUM([甲>乙],1)+1,0)\", 6],\n];\nconst ROW = { 甲: 7, 乙: 2, 空: '', '甲>乙': 4, 'a&b': 9 };\n\ndescribe('函数后面接着算', () => {\n  it.each(CASES)('%s = %s', (formula, want) => {\n    const got = evaluateFormula(formula, ROW, { resultType: 'number' });\n    if (typeof want === 'number') expect(got).toBeCloseTo(want, 9);\n    else expect(got).toBe(want);\n  });\n\n  it('用 & 连接文字：设置时拦下，运行时留空并提示', () => {\n    expect(formulaFunctionError('[甲]&\"元\"')).toContain('请改用 CONCAT');\n    expect(formulaFunctionError('CONCAT(\"a&b\",[a&b])')).toBe('');\n    expect(describeUnsupportedDataFactoryFunctions('[甲]&\"元\"')).toContain('请改用 CONCAT');\n    expect(describeUnsupportedDataFactoryFunctions('CONCAT(\"a&b\",[a&b])')).toBe('');\n    expect(\n      collectFormulaInputIssues(() => evaluateFormula('[甲]&\"元\"', ROW, { resultType: 'number' })),\n    ).toEqual(['公式里不支持用 & 连接文字，请改用 CONCAT。']);\n  });\n});\n"};

export default function e1FormulaFix({ vueweb, newcube, path, fs, patchReplaceAll, checkOnly }) {
  const roots = { vueweb, newcube };
  for (const { root, rel, a, b } of OPS) {
    if (!roots[root]) continue;
    const file = path.join(roots[root], rel);
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(b)) continue;
    patchReplaceAll({ file, marker: b, search: a, replacement: b, expect: 1 });
  }
  if (vueweb && !checkOnly) {
    const file = path.join(vueweb, NEW_FILE.rel);
    if (!fs.existsSync(file) || fs.readFileSync(file, 'utf8') !== NEW_FILE.content) fs.writeFileSync(file, NEW_FILE.content);
  }
}
