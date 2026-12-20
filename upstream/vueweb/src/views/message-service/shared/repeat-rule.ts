import dayjs from 'dayjs';
import isoWeek from 'dayjs/plugin/isoWeek';

dayjs.extend(isoWeek);

export type RepeatCycle = '不重复' | '每天' | '每周' | '每月';

export const REPEAT_CYCLE_OPTIONS: RepeatCycle[] = ['不重复', '每天', '每周', '每月'];

export const REPEAT_WEEKDAY_OPTIONS = [
  { label: '周一', value: 1 },
  { label: '周二', value: 2 },
  { label: '周三', value: 3 },
  { label: '周四', value: 4 },
  { label: '周五', value: 5 },
  { label: '周六', value: 6 },
  { label: '周日', value: 7 },
] as const;

export const REPEAT_MONTH_DAY_OPTIONS = Array.from({ length: 31 }, (_, index) => ({
  label: `${index + 1} 号`,
  value: index + 1,
}));

export interface RepeatRuleFields {
  repeatCycle: string;
  repeatSendTime: string;
  repeatWeekday: number;
  repeatMonthDay: number;
  repeatEndDate: string;
  repeatEndWeek: string;
  repeatEndMonth: string;
}

export function createDefaultRepeatRuleFields(): RepeatRuleFields {
  return {
    repeatCycle: '不重复',
    repeatSendTime: '09:00',
    repeatWeekday: 5,
    repeatMonthDay: 15,
    repeatEndDate: '',
    repeatEndWeek: '',
    repeatEndMonth: '',
  };
}

export function isRepeatCycleActive(repeatCycle: string) {
  return repeatCycle !== '不重复';
}

export function getRepeatWeekdayLabel(weekday: number) {
  return REPEAT_WEEKDAY_OPTIONS.find((item) => item.value === weekday)?.label ?? `${weekday}`;
}

export function formatWeekPickerLabel(value: string) {
  if (!value) return '—';
  const parsed = dayjs(value);
  if (!parsed.isValid()) return value;
  return `${parsed.format('YYYY')} 年第 ${parsed.isoWeek()} 周`;
}

export function formatMonthPickerLabel(value: string) {
  if (!value) return '—';
  const matched = value.match(/^(\d{4})-(\d{2})$/);
  if (!matched) return value;
  return `${matched[1]}年${matched[2]}月`;
}

export function formatRepeatSendTimeSummary(fields: RepeatRuleFields) {
  const time = fields.repeatSendTime || '—';
  switch (fields.repeatCycle) {
    case '每天':
      return time;
    case '每周':
    case '每两周':
      return `${getRepeatWeekdayLabel(fields.repeatWeekday)} ${time}`.trim();
    case '每月':
    case '每年':
      return `${fields.repeatMonthDay} 号 ${time}`.trim();
    default:
      return '—';
  }
}

export function formatRepeatEndTimeSummary(fields: RepeatRuleFields) {
  switch (fields.repeatCycle) {
    case '每天':
    case '每年':
      return fields.repeatEndDate || formatMonthPickerLabel(fields.repeatEndMonth);
    case '每周':
    case '每两周': {
      const weekLabel = formatWeekPickerLabel(fields.repeatEndWeek);
      return weekLabel !== '—' ? weekLabel : fields.repeatEndDate || '—';
    }
    case '每月':
      return formatMonthPickerLabel(fields.repeatEndMonth) || fields.repeatEndDate || '—';
    default:
      return '—';
  }
}
