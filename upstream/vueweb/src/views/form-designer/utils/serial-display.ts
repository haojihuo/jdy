import type { FieldSchema } from '../types/schema';

export type SerialRule =
  | {
      id: string;
      type: 'counter';
      digits?: number;
      fixedDigits?: boolean;
      resetCycle?: 'none' | 'day' | 'month' | 'year' | string;
      initialValue?: number;
    }
  | {
      id: string;
      type: 'date';
      formatMode?: 'preset' | 'custom';
      preset?: 'yyyy' | 'yyyyMM' | 'yyyyMMdd' | string;
      customFormat?: string;
    }
  | { id: string; type: 'literal'; value?: string };

export function ensureSerialSettings(field: FieldSchema): void {
  if (!field.specialSettings) field.specialSettings = {};
  const rules = field.specialSettings.rules;
  if (!Array.isArray(rules) || !rules.length) {
    field.specialSettings.rules = [
      {
        id: `counter_${Date.now()}`,
        type: 'counter',
        digits: 5,
        fixedDigits: true,
        resetCycle: 'none',
        initialValue: 1,
      } satisfies SerialRule,
    ];
  }
}

export function getResetCycleLabel(value: unknown): string {
  const v = String(value || '');
  return (
    (
      {
        none: '不自动重置',
        day: '每天重置',
        month: '每月重置',
        year: '每年重置',
      } as Record<string, string>
    )[v] || '不自动重置'
  );
}

/** 与后端 FormSerialNumberGenerator 的日期令牌集合一致 */
const SERIAL_DATE_TOKEN_RE = /yyyy|yy|MM|dd|HH|mm|ss/g;
const SERIAL_DATE_TOKEN_PREVIEW: Record<string, string> = {
  yyyy: '2015',
  yy: '15',
  MM: '01',
  dd: '01',
  HH: '12',
  mm: '00',
  ss: '00',
};
/** 自定义格式中令牌以外允许出现的分隔字符 */
const SERIAL_DATE_LITERAL_RE = /^[\s\-_/.:年月日时分秒]*$/;

/** 校验自定义日期格式，合法返回空串，否则返回提示文案 */
export function validateSerialCustomDateFormat(format: unknown): string {
  const text = String(format ?? '').trim();
  if (!text) return '请输入自定义格式';
  if (!text.match(SERIAL_DATE_TOKEN_RE)) return '至少包含一个日期占位符，如 yyyy、MM、dd';
  if (!SERIAL_DATE_LITERAL_RE.test(text.replace(SERIAL_DATE_TOKEN_RE, ''))) {
    return '仅支持 yyyy、yy、MM、dd、HH、mm、ss，以及 - _ / . : 空格和年月日时分秒';
  }
  return '';
}

/** 令牌外字符原样保留；不含令牌时回退 yyyyMMdd，与服务端生成结果一致 */
export function previewCustomDateFormat(format: unknown): string {
  const text = String(format || '');
  const pattern = text.match(SERIAL_DATE_TOKEN_RE) ? text : 'yyyyMMdd';
  return pattern.replace(
    SERIAL_DATE_TOKEN_RE,
    (token) => SERIAL_DATE_TOKEN_PREVIEW[token] ?? token,
  );
}

export function getSerialDatePreview(rule: SerialRule): string {
  if (rule.type !== 'date') return '';
  if (rule.formatMode === 'preset') {
    return (
      (
        {
          yyyy: '2015',
          yyyyMM: '201501',
          yyyyMMdd: '20150101',
        } as Record<string, string>
      )[String(rule.preset || '')] || '2015'
    );
  }
  return previewCustomDateFormat(rule.customFormat || 'yyyyMMdd');
}

export function getSerialResetSummary(field: FieldSchema): string {
  ensureSerialSettings(field);
  const rules = (field.specialSettings.rules || []) as SerialRule[];
  const counterRule = rules.find((r) => r.type === 'counter') as SerialRule | undefined;
  if (!counterRule || counterRule.type !== 'counter') return '暂无计数规则';
  return `暂未开始计数，下一条数据提交时计数值为${counterRule.initialValue || 1}`;
}

export function getSerialPreview(field: FieldSchema): string {
  ensureSerialSettings(field);
  const rules = (field.specialSettings.rules || []) as SerialRule[];
  return rules
    .map((rule) => {
      if (rule.type === 'counter') {
        const digits = Number(rule.digits || 5);
        return String(rule.initialValue || 1).padStart(
          rule.fixedDigits === false ? 1 : digits,
          '0',
        );
      }
      if (rule.type === 'date') return getSerialDatePreview(rule);
      return rule.value || '';
    })
    .filter((part) => part.trim() !== '')
    .join('-');
}

export function renderSerialRuleSummary(rule: SerialRule): {
  left: string;
  right: string;
  rightPlaceholder?: boolean;
} {
  if (rule.type === 'counter') {
    return {
      left: '自动计数',
      right: `${rule.digits || 5}位数字,${getResetCycleLabel(rule.resetCycle)}`,
    };
  }
  if (rule.type === 'date') {
    return { left: '提交日期', right: `格式：${getSerialDatePreview(rule)}` };
  }
  const v = String(rule.value || '');
  return { left: '固定字符', right: v || '请输入内容', rightPlaceholder: !v };
}
