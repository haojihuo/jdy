import { isSupportedOperator, normalizeOperatorForFieldType } from '../constants/color-setting';
import type {
  AggregateColorApplyScope,
  AggregateColorCondition,
  AggregateColorRule,
  AggregateColorRuleMode,
  AggregateColumnRef,
  AggregateFieldType,
} from '../types/schema';

export type AggregateRow = Record<string, unknown>;

const DAY_MS = 24 * 60 * 60 * 1000;

/** 支持 2026-09-14、2026/9/14、2026-09-14 10:30、2026-09-14 10:30:00 */
const DATE_PATTERN = /^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/;

interface DateValue {
  stamp: number;
  hasTime: boolean;
}

function cellText(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value);
}

function numberOf(text: string): number | null {
  const trimmed = text.trim();
  if (trimmed === '') return null;
  const value = Number(trimmed);
  return Number.isFinite(value) ? value : null;
}

function dateOf(text: string): DateValue | null {
  const matched = DATE_PATTERN.exec(text.trim().replace(/\//g, '-'));
  if (!matched) return null;

  const [, year, month, day, hour, minute, second] = matched;
  const hasTime = hour !== undefined;
  const stamp = Date.UTC(
    Number(year),
    Number(month) - 1,
    Number(day),
    hasTime ? Number(hour) : 0,
    minute ? Number(minute) : 0,
    second ? Number(second) : 0,
  );

  return Number.isFinite(stamp) ? { stamp, hasTime } : null;
}

function compareText(left: string, right: string): number {
  if (left === right) return 0;
  return left.localeCompare(right);
}

/** 日期两端只要有一侧没写时分秒，就只比到天，免得「等于某天」要求补全时间 */
function compareDate(left: DateValue, right: DateValue): number {
  if (left.hasTime && right.hasTime) {
    return left.stamp - right.stamp;
  }
  return Math.floor(left.stamp / DAY_MS) - Math.floor(right.stamp / DAY_MS);
}

/**
 * 按字段类型比较单元格值与条件值，两者在该类型下比不了时返回 null。
 *
 * 数值列物化成 decimal，取回来是 75.0000 这种带小数位的文本，按数值比才能和「等于 75」对上；
 * 日期列同理，按时间先后比，不能落到字符串序。
 */
function compareValues(left: string, right: string, type: AggregateFieldType): number | null {
  if (type === 'integer' || type === 'number') {
    const leftNumber = numberOf(left);
    const rightNumber = numberOf(right);
    if (leftNumber === null || rightNumber === null) return null;
    return leftNumber - rightNumber;
  }

  if (type === 'date' || type === 'datetime') {
    const leftDate = dateOf(left);
    const rightDate = dateOf(right);
    if (leftDate === null || rightDate === null) return null;
    return compareDate(leftDate, rightDate);
  }

  return compareText(left, right);
}

function conditionMatches(
  row: AggregateRow,
  condition: AggregateColorCondition,
  type: AggregateFieldType = 'string',
): boolean {
  const left = cellText(row[condition.field]);
  const right = cellText(condition.value);
  const compared = compareValues(left, right, type);

  switch (condition.operator) {
    case 'empty':
      return left.trim() === '';
    case 'notEmpty':
      return left.trim() !== '';
    case 'contains':
      return left.includes(right);
    case 'notContains':
      return !left.includes(right);
    case 'equals':
      return compared === 0;
    // 比不了就谈不上相等
    case 'notEquals':
      return compared !== 0;
    case 'gt':
      return compared !== null && compared > 0;
    case 'gte':
      return compared !== null && compared >= 0;
    case 'lt':
      return compared !== null && compared < 0;
    case 'lte':
      return compared !== null && compared <= 0;
    default:
      return false;
  }
}

/**
 * 单元格背景色求值器。
 *
 * 字段类型只在这里查一次，条件求值时按各自字段的类型比较。
 * 多张卡片同时命中时靠后的优先，与面板从上到下的叠加顺序一致；
 * 命中不了就返回空串（保持原样，不隐藏该行）。
 */
export function createCellColorResolver(
  columns: AggregateColumnRef[],
  rules: AggregateColorRule[],
): (row: AggregateRow, fieldName: string) => string {
  const types = new Map(columns.map((column) => [column.name, column.type]));
  const ordered = [...rules].reverse().filter((rule) => rule.colorEnabled && rule.color);

  function matches(row: AggregateRow, condition: AggregateColorCondition): boolean {
    return conditionMatches(row, condition, types.get(condition.field) ?? 'string');
  }

  /** 该卡片是否要给 (row, fieldName) 这个单元格上色 */
  function ruleHits(row: AggregateRow, fieldName: string, rule: AggregateColorRule): boolean {
    const conditions = rule.conditions.filter((condition) => condition.field);
    if (!conditions.length) return false;

    // 条件共同生效：整行同时命中全部条件，整行上色
    if (rule.mode === 'joint') {
      return conditions.every((condition) => matches(row, condition));
    }

    // 条件各自生效 + 行应用：任一条件命中，整行上色
    if (rule.applyScope === 'row') {
      return conditions.some((condition) => matches(row, condition));
    }

    // 条件各自生效 + 列应用：命中的条件只给自己那一列上色
    return conditions.some((condition) => condition.field === fieldName && matches(row, condition));
  }

  return (row, fieldName) => ordered.find((rule) => ruleHits(row, fieldName, rule))?.color ?? '';
}

function nextId(prefix: string): string {
  return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
}

export function createColorCondition(column?: AggregateColumnRef): AggregateColorCondition {
  return {
    id: nextId('cond'),
    field: column?.name ?? '',
    fieldCode: column?.code ?? '',
    operator: normalizeOperatorForFieldType(column?.type ?? 'string', 'equals'),
    value: '',
  };
}

export function createColorRule(column?: AggregateColumnRef): AggregateColorRule {
  return {
    id: nextId('rule'),
    mode: 'joint',
    applyScope: 'row',
    color: '',
    colorEnabled: false,
    conditions: [createColorCondition(column)],
  };
}

interface RawRule {
  id?: unknown;
  mode?: unknown;
  /** 旧结构里条件关系存在 matchMode 上 */
  matchMode?: unknown;
  applyScope?: unknown;
  color?: unknown;
  colorEnabled?: unknown;
  conditions?: unknown;
}

function isRuleShaped(item: unknown): boolean {
  return Array.isArray((item as RawRule | null)?.conditions);
}

function normalizeMode(raw: RawRule): AggregateColorRuleMode {
  if (raw.mode === 'joint' || raw.mode === 'independent') return raw.mode;
  // 旧结构：满足所有条件 → 共同生效；满足任一条件 → 各自生效
  return raw.matchMode === 'any' ? 'independent' : 'joint';
}

function normalizeApplyScope(raw: RawRule, mode: AggregateColorRuleMode): AggregateColorApplyScope {
  if (mode === 'joint') return 'row';
  return raw.applyScope === 'column' ? 'column' : 'row';
}

function normalizeCondition(item: unknown, index: number): AggregateColorCondition {
  const condition = (item ?? {}) as Partial<AggregateColorCondition>;
  return {
    id: typeof condition.id === 'string' && condition.id ? condition.id : `cond_${index + 1}`,
    field: typeof condition.field === 'string' ? condition.field : '',
    fieldCode: typeof condition.fieldCode === 'string' ? condition.fieldCode : '',
    operator: isSupportedOperator(condition.operator) ? condition.operator : 'equals',
    value: typeof condition.value === 'string' ? condition.value : '',
  };
}

/**
 * 兼容更早的「一页共用一个条件关系 + 每条条件各带颜色」结构。
 *
 * 满足所有条件：整页条件本就要一起命中，合成一张共同生效的卡片，按行上色；
 * 满足任一条件：每条条件各自成卡，保留原来「只给自己那一列上色」的效果。
 */
function flatConditionsToRawRules(items: unknown[], legacyMatchMode: unknown): RawRule[] {
  if (!items.length) return [];

  if (legacyMatchMode === 'any') {
    return items.map((item) => {
      const condition = (item ?? {}) as { color?: unknown; colorEnabled?: unknown };
      return {
        mode: 'independent',
        applyScope: 'column',
        color: condition.color,
        colorEnabled: condition.colorEnabled,
        conditions: [item],
      } satisfies RawRule;
    });
  }

  const colored = items.find((item) => {
    const condition = (item ?? {}) as { color?: unknown; colorEnabled?: unknown };
    return condition.colorEnabled === true && Boolean(condition.color);
  }) as { color?: unknown } | undefined;

  return [
    {
      mode: 'joint',
      applyScope: 'row',
      color: colored?.color,
      colorEnabled: Boolean(colored),
      conditions: items,
    },
  ];
}

export interface NormalizeColorRulesOptions {
  /** 更早版本里存在 schema 上的整页条件关系（all / any） */
  legacyMatchMode?: unknown;
  /**
   * 传入时额外丢弃字段已不存在的条件。
   *
   * 加载 schema 时不要传，避免取数前 columns 为空导致条件被误清；
   * 取消勾选字段后由编辑器带字段清单再清洗一次。
   */
  availableColumns?: AggregateColumnRef[];
}

/** 整形数据范围卡；同时兼容更早的两种存储结构 */
export function normalizeColorRules(
  raw: unknown,
  options: NormalizeColorRulesOptions = {},
): AggregateColorRule[] {
  const items = Array.isArray(raw) ? raw : [];
  const rawRules: RawRule[] = [
    ...items.filter(isRuleShaped).map((item) => item as RawRule),
    ...flatConditionsToRawRules(
      items.filter((item) => !isRuleShaped(item)),
      options.legacyMatchMode,
    ),
  ];

  const columnByName = options.availableColumns
    ? new Map(options.availableColumns.map((column) => [column.name, column]))
    : null;

  return rawRules.map((rawRule, ruleIndex) => {
    const mode = normalizeMode(rawRule);
    const color = typeof rawRule.color === 'string' ? rawRule.color : '';
    const rawConditions = Array.isArray(rawRule.conditions) ? rawRule.conditions : [];

    const conditions = rawConditions
      .map(normalizeCondition)
      .filter((condition) => Boolean(condition.field))
      .filter((condition) => !columnByName || columnByName.has(condition.field))
      .map((condition) => {
        // 字段类型要拿到字段清单才知道，此时顺带把不适用于该类型的运算符收回去
        const column = columnByName?.get(condition.field);
        if (!column) return condition;
        return {
          ...condition,
          fieldCode: column.code,
          operator: normalizeOperatorForFieldType(column.type, condition.operator),
        };
      });

    return {
      id: typeof rawRule.id === 'string' && rawRule.id ? rawRule.id : `rule_${ruleIndex + 1}`,
      mode,
      applyScope: normalizeApplyScope(rawRule, mode),
      color,
      colorEnabled: rawRule.colorEnabled === true && Boolean(color),
      conditions,
    } satisfies AggregateColorRule;
  });
}
