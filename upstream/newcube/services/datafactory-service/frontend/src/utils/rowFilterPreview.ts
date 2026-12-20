/**
 * 筛选节点：在内存中对预览行应用条件（与后端预览语义对齐，列键为 field_name / 预览列名）。
 */

import { FILTER_OPERATORS } from '../components/data-factory/filter/filterOperators'

export interface RowFilterCondition {
  fieldCode: string
  fieldName: string
  fieldType: string
  operator: string
  value: unknown
}

export interface RowFilterConfig {
  logic: 'AND' | 'OR'
  conditions: RowFilterCondition[]
}

function parseListValue(raw: unknown): string[] {
  if (Array.isArray(raw)) return raw.map((x) => String(x).trim()).filter(Boolean)
  if (typeof raw === 'string') {
    return raw
      .split(/[,，;；]/)
      .map((s) => s.trim())
      .filter(Boolean)
  }
  return []
}

function cellValue(row: Record<string, unknown>, fieldCode: string): unknown {
  if (Object.prototype.hasOwnProperty.call(row, fieldCode)) return row[fieldCode]
  return undefined
}

function isNullish(v: unknown): boolean {
  return v === null || v === undefined || v === ''
}

function compareNum(a: number, b: number): number {
  if (a < b) return -1
  if (a > b) return 1
  return 0
}

function toNumber(v: unknown): number | null {
  if (typeof v === 'number' && !Number.isNaN(v)) return v
  if (typeof v === 'string' && v.trim() !== '') {
    const n = Number(v)
    return Number.isFinite(n) ? n : null
  }
  return null
}

function matchOne(row: Record<string, unknown>, c: RowFilterCondition): boolean {
  const v = cellValue(row, c.fieldCode)
  const op = String(c.operator || '').trim()
  const rhs = c.value

  switch (op) {
    case 'IS NULL':
      return v === null || v === undefined
    case 'IS NOT NULL':
      return v !== null && v !== undefined
    case '=':
      return String(v ?? '') === String(rhs ?? '')
    case '!=':
      return String(v ?? '') !== String(rhs ?? '')
    case '>': {
      const a = toNumber(v)
      const b = toNumber(rhs)
      return a !== null && b !== null && compareNum(a, b) > 0
    }
    case '>=': {
      const a = toNumber(v)
      const b = toNumber(rhs)
      return a !== null && b !== null && compareNum(a, b) >= 0
    }
    case '<': {
      const a = toNumber(v)
      const b = toNumber(rhs)
      return a !== null && b !== null && compareNum(a, b) < 0
    }
    case '<=': {
      const a = toNumber(v)
      const b = toNumber(rhs)
      return a !== null && b !== null && compareNum(a, b) <= 0
    }
    case 'LIKE': {
      const s = String(v ?? '').toLowerCase()
      const sub = String(rhs ?? '').toLowerCase()
      return sub !== '' && s.includes(sub)
    }
    case 'NOT LIKE': {
      const s = String(v ?? '').toLowerCase()
      const sub = String(rhs ?? '').toLowerCase()
      return sub === '' || !s.includes(sub)
    }
    case 'IN': {
      const list = parseListValue(rhs)
      if (list.length === 0) return false
      const set = new Set(list.map((x) => x.toLowerCase()))
      return set.has(String(v ?? '').toLowerCase())
    }
    case 'NOT IN': {
      const list = parseListValue(rhs)
      if (list.length === 0) return true
      const set = new Set(list.map((x) => x.toLowerCase()))
      return !set.has(String(v ?? '').toLowerCase())
    }
    default:
      return true
  }
}

/** 若配置无效或无条件，原样返回上游形状 */
export function applyRowFilterPreview(
  columns: string[],
  rows: Array<Record<string, unknown>>,
  cfg: RowFilterConfig | null | undefined,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!cfg || !Array.isArray(cfg.conditions) || cfg.conditions.length === 0) {
    return { columns: [...columns], rows: rows.map((r) => ({ ...r })) }
  }
  const logic = cfg.logic === 'OR' ? 'OR' : 'AND'
  const conds = cfg.conditions.filter((c) => c.fieldCode && String(c.fieldCode).trim() !== '')
  if (conds.length === 0) {
    return { columns: [...columns], rows: rows.map((r) => ({ ...r })) }
  }

  const filtered = rows.filter((row) => {
    const results = conds.map((c) => {
      if (!c.operator) return true
      if (c.operator !== 'IS NULL' && c.operator !== 'IS NOT NULL') {
        if (c.value === null || c.value === undefined) {
          return false
        }
        if (c.operator === 'IN' && parseListValue(c.value).length === 0) {
          return false
        }
        if (
          (c.operator === '=' || c.operator === '!=' || c.operator === 'LIKE' || c.operator === 'NOT LIKE') &&
          isNullish(c.value)
        ) {
          return false
        }
        if ((c.operator === '>' || c.operator === '>=' || c.operator === '<' || c.operator === '<=') && isNullish(c.value)) {
          return false
        }
      }
      return matchOne(row, c)
    })
    return logic === 'OR' ? results.some(Boolean) : results.every(Boolean)
  })

  return { columns: [...columns], rows: filtered }
}

/** 从节点 config 读取筛选配置（兼容 camelCase） */
export function readRowFilterConfig(raw: Record<string, unknown> | undefined): RowFilterConfig {
  const o = raw ?? {}
  const logic = (o.row_filter_logic === 'OR' || o.rowFilterLogic === 'OR' ? 'OR' : 'AND') as 'AND' | 'OR'
  const arr = (o.row_filter_conditions ?? o.rowFilterConditions) as unknown
  const conditions: RowFilterCondition[] = Array.isArray(arr)
    ? arr
        .map((x) => x as Record<string, unknown>)
        .map((x) => ({
          fieldCode: String(x.fieldCode ?? x.field_code ?? '').trim(),
          fieldName: String(x.fieldName ?? x.field_name ?? '').trim(),
          fieldType: String(x.fieldType ?? x.field_type ?? 'string').trim(),
          operator: String(x.operator ?? '=').trim(),
          value: x.value,
        }))
        .filter((c) => c.fieldCode !== '')
    : []
  return { logic, conditions }
}

/** 发布/画布校验：返回人类可读错误列表（空表示通过） */
export function collectRowFilterValidationErrors(
  cfg: RowFilterConfig | null | undefined,
  upstreamColumnLabels: string[],
): string[] {
  const errs: string[] = []
  const c = cfg ?? { logic: 'AND', conditions: [] }
  if (!c.conditions.length) {
    errs.push('须至少配置一条筛选条件')
    return errs
  }
  const colSet = new Set(upstreamColumnLabels.filter((c) => String(c).trim() !== ''))
  const allowedOps = new Set<string>(FILTER_OPERATORS.map((x) => x.value))
  for (const row of c.conditions) {
    const code = String(row.fieldCode ?? '').trim()
    if (!code) {
      errs.push('每条条件须选择字段')
      break
    }
    const display = String(row.fieldName ?? '').trim()
    if (!colSet.has(code) && !(display !== '' && colSet.has(display))) {
      errs.push(`筛选字段「${row.fieldName || code}」须来自上游输出列`)
      break
    }
    const op = String(row.operator ?? '').trim()
    if (!op || !allowedOps.has(op)) {
      errs.push('存在无效或未填写的运算符')
      break
    }
    if (op === 'IS NULL' || op === 'IS NOT NULL') continue
    if (op === 'IN') {
      if (parseListValue(row.value).length === 0) {
        errs.push('「属于」须填写至少一个取值（逗号分隔）')
        break
      }
      continue
    }
    if (op === 'NOT IN' && parseListValue(row.value).length === 0) continue
    if (row.value === null || row.value === undefined || String(row.value).trim() === '') {
      errs.push(`条件「${row.fieldName || code}」须填写比较值`)
      break
    }
  }
  return errs
}
