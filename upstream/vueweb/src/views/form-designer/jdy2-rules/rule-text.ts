import type {
  FormRule,
  FormRuleApplyOn,
  FormRuleBound,
  FormRuleCondition,
  FormRuleField,
  FormRuleOp,
  FormRulePatternPreset,
  FormRuleType,
} from '@/service/api/jdy2-form-rules';

/** 表单校验规则（Z2）：配置页用的文案、字段分类、规则一句话摘要 */

export const RULE_TYPE_OPTIONS: Array<{ value: FormRuleType; label: string; hint: string }> = [
  { value: 'unique', label: '字段唯一', hint: '1–3 个字段的组合不能与已有记录重复' },
  { value: 'range', label: '数值 / 日期范围', hint: '限定最小值、最大值，可引用其他字段（如结束日期 ≥ 开始日期）' },
  { value: 'pattern', label: '文本格式', hint: '手机号、座机、邮箱、统一社会信用代码、身份证或自定义正则' },
  { value: 'required_if', label: '条件必填', hint: '当某字段满足条件时，另外几个字段必须填写' },
  { value: 'ref_precondition', label: '关联记录前置', hint: '选择数据关联的记录必须满足条件才能提交' },
  { value: 'lock', label: '记录锁定', hint: '满足条件的记录不允许编辑（或只锁定部分字段）' },
];

export const RULE_TYPE_LABELS: Record<FormRuleType, string> = Object.fromEntries(
  RULE_TYPE_OPTIONS.map(o => [o.value, o.label]),
) as Record<FormRuleType, string>;

export const OP_OPTIONS: Array<{ value: FormRuleOp; label: string }> = [
  { value: 'eq', label: '等于' },
  { value: 'ne', label: '不等于' },
  { value: 'in', label: '等于其中之一' },
  { value: 'not_in', label: '不等于其中任何一个' },
  { value: 'empty', label: '为空' },
  { value: 'not_empty', label: '不为空' },
  { value: 'gt', label: '大于' },
  { value: 'lt', label: '小于' },
];

export const OP_LABELS = Object.fromEntries(OP_OPTIONS.map(o => [o.value, o.label])) as Record<FormRuleOp, string>;

export const PRESET_OPTIONS: Array<{ value: FormRulePatternPreset; label: string }> = [
  { value: 'mobile', label: '手机号' },
  { value: 'tel', label: '座机号码' },
  { value: 'email', label: '邮箱' },
  { value: 'uscc', label: '统一社会信用代码（含校验位）' },
  { value: 'id_card', label: '身份证号（18 位，含校验位）' },
  { value: 'custom', label: '自定义正则' },
];

export const APPLY_ON_OPTIONS: Array<{ value: FormRuleApplyOn; label: string }> = [
  { value: 'create', label: '新增' },
  { value: 'update', label: '编辑' },
  { value: 'import', label: '导入' },
];

const TEXT_TYPES = ['input_text', 'textarea'];
const NUMBER_TYPES = ['number', 'currency', 'percent'];
const DATE_TYPES = ['date_time', 'date', 'datetime'];
const UNIQUE_TYPES = [...TEXT_TYPES, ...NUMBER_TYPES, ...DATE_TYPES, 'radio', 'select', 'serial_number'];
const CONDITION_TYPES = [...TEXT_TYPES, ...NUMBER_TYPES, ...DATE_TYPES, 'radio', 'select', 'checkbox', 'multi_select', 'serial_number'];

export type FieldKind = 'unique' | 'range' | 'pattern' | 'condition' | 'select_data' | 'date' | 'any';

export function fieldsOfKind(fields: FormRuleField[], kind: FieldKind): FormRuleField[] {
  switch (kind) {
    case 'unique':
      return fields.filter(f => UNIQUE_TYPES.includes(f.type));
    case 'range':
      return fields.filter(f => NUMBER_TYPES.includes(f.type) || DATE_TYPES.includes(f.type));
    case 'pattern':
      return fields.filter(f => TEXT_TYPES.includes(f.type));
    case 'condition':
      return fields.filter(f => CONDITION_TYPES.includes(f.type));
    case 'select_data':
      return fields.filter(f => f.type === 'select_data');
    case 'date':
      return fields.filter(f => DATE_TYPES.includes(f.type));
    default:
      return fields;
  }
}

export function isDateField(f: FormRuleField | undefined): boolean {
  return Boolean(f && DATE_TYPES.includes(f.type));
}

function label(map: Map<string, FormRuleField>, code: string | undefined): string {
  if (!code) return '?';
  return `「${map.get(code)?.label ?? code}」`;
}

function valueText(v: unknown): string {
  if (Array.isArray(v)) return v.map(String).join('、');
  if (v === null || v === undefined) return '';
  return String(v);
}

function condText(map: Map<string, FormRuleField>, c: FormRuleCondition | undefined): string {
  if (!c) return '';
  const tail = c.op === 'empty' || c.op === 'not_empty' ? '' : ` ${valueText(c.value)}`;
  return `${label(map, c.field)}${OP_LABELS[c.op] ?? c.op}${tail}`;
}

function boundText(map: Map<string, FormRuleField>, b: FormRuleBound | undefined): string {
  if (!b) return '';
  return b.kind === 'field' ? label(map, b.field) : valueText(b.value);
}

/** 规则一句话摘要 */
export function describeRule(rule: FormRule, fields: FormRuleField[]): string {
  const map = new Map(fields.map(f => [f.code, f]));
  const c = rule.config ?? {};
  switch (rule.type) {
    case 'unique':
      return `${(c.fields ?? []).map(f => label(map, f)).join(' + ')} 不能重复${c.include_drafts ? '（含草稿）' : ''}`;
    case 'range': {
      const parts: string[] = [];
      if (c.min) parts.push(`≥ ${boundText(map, c.min)}`);
      if (c.max) parts.push(`≤ ${boundText(map, c.max)}`);
      return `${label(map, c.field)} ${parts.join(' 且 ')}`;
    }
    case 'pattern':
      return `${label(map, c.field)} 必须是${PRESET_OPTIONS.find(p => p.value === c.preset)?.label ?? '指定格式'}${c.preset === 'custom' && c.regex ? `：${c.regex}` : ''}`;
    case 'required_if':
      return `当 ${condText(map, c.when)} 时，${(c.fields ?? []).map(f => label(map, f)).join('、')} 必填`;
    case 'ref_precondition':
      return `${label(map, c.field)} 关联的记录，其「${c.target_label || c.target_field}」须${OP_LABELS[c.op as FormRuleOp] ?? ''}${c.op === 'empty' || c.op === 'not_empty' ? '' : ` ${valueText(c.value)}`}`;
    case 'lock': {
      const conds: string[] = [];
      if (c.when) conds.push(condText(map, c.when));
      if (c.date) {
        conds.push(
          c.date.mode !== 'expired'
            ? `${label(map, c.date.field)} 起 ${c.date.days} 天内`
            : `${label(map, c.date.field)} 起满 ${c.date.days} 天后`,
        );
      }
      const what = (c.fields ?? []).length ? `锁定 ${(c.fields ?? []).map(f => label(map, f)).join('、')}` : '整条记录不可编辑';
      return `当 ${conds.join(' 且 ')} 时，${what}${c.lock_delete ? '、不可删除' : ''}${c.exempt_super_admin ? '（企业超管不受限）' : ''}`;
    }
    default:
      return '';
  }
}
