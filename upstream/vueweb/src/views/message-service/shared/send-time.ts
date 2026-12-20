import dayjs, { type Dayjs } from 'dayjs';
import customParseFormat from 'dayjs/plugin/customParseFormat';
import timezone from 'dayjs/plugin/timezone';
import utc from 'dayjs/plugin/utc';
import { computeNextRepeatSendTime } from './repeat-schedule';

dayjs.extend(utc);
dayjs.extend(timezone);
dayjs.extend(customParseFormat);

/** 中国北京时间（Asia/Shanghai） */
export const BEIJING_TZ = 'Asia/Shanghai';

const SEND_TIME_FORMATS = ['YYYY-MM-DD HH:mm:ss', 'YYYY-MM-DD HH:mm', 'YYYY-MM-DD'] as const;
const FIXED_SEND_TIME_FORMAT = 'YYYY-MM-DD HH:mm';

export function beijingNow(): Dayjs {
  return dayjs().tz(BEIJING_TZ);
}

export function formatBeijingNow(format = 'YYYY-MM-DD HH:mm:ss'): string {
  return beijingNow().format(format);
}

/** 固定发送时间只精确到「分」，比较时统一落到分钟，避免同一分钟内被秒级判成过期 */
export function startOfBeijingMinute(value: Dayjs = beijingNow()): Dayjs {
  return value.startOf('minute');
}

function safeTz(value: Dayjs): Dayjs | null {
  if (!value.isValid()) return null;
  try {
    const zoned = value.tz(BEIJING_TZ, true);
    return zoned.isValid() ? zoned : null;
  } catch {
    return null;
  }
}

/** 解析发送时间（按北京时间理解，永不抛错） */
export function parseSendDateTime(value: unknown): Dayjs | null {
  if (value === null || value === undefined || value === '') return null;

  if (dayjs.isDayjs(value)) {
    return value.isValid() ? safeTz(value) : null;
  }

  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return null;
    return safeTz(dayjs(value));
  }

  const raw = String(value).trim();
  if (!raw) return null;

  for (const format of SEND_TIME_FORMATS) {
    const parsed = dayjs(raw, format, true);
    if (parsed.isValid()) {
      const zoned = safeTz(parsed);
      if (zoned) return zoned;
    }
  }

  const loose = dayjs(raw);
  return safeTz(loose);
}

/** 统一为固定发送时间字符串（供 v-model / 提交使用） */
export function toFixedSendTimeString(value: unknown): string {
  const parsed = parseSendDateTime(value);
  if (parsed) return parsed.format(FIXED_SEND_TIME_FORMAT);
  return typeof value === 'string' ? value.trim() : '';
}

/**
 * 是否已超过设定的发送「分钟」。
 * 例：设定 14:27 → 在 14:27:00～14:27:59 内不算过期；从 14:28 起才算过期。
 * 只按「分」比较，忽略秒差（控件本身也只到分钟）。
 */
export function isSendTimeInPast(value: unknown, now: Dayjs = beijingNow()): boolean {
  const parsed = parseSendDateTime(value);
  if (!parsed) return false;
  return startOfBeijingMinute(parsed).isBefore(startOfBeijingMinute(now));
}

/**
 * 新建校验：允许「当前分钟」及之后（可用「此刻」）。
 * 只拒绝已经过去的分钟；不要求必须再晚 1 分钟。
 * 点创建后：任务默认停用。未来时间到列表启用后走 crontab；「当前分钟/此刻」在停用态走 Api.pushmessage。
 */
export function validateFutureFixedSendTime(value: unknown): { valid: boolean; message?: string } {
  const raw = toFixedSendTimeString(value);
  if (!raw) {
    return { valid: false, message: '请选择固定发送时间' };
  }

  const parsed = parseSendDateTime(raw);
  if (!parsed) {
    return { valid: false, message: '发送时间格式无效' };
  }

  if (isSendTimeInPast(parsed)) {
    const nowLabel = formatBeijingNow(FIXED_SEND_TIME_FORMAT);
    return {
      valid: false,
      message: `发送时间不能早于当前北京时间（${nowLabel}）`,
    };
  }

  return { valid: true };
}

/** 是否选定「当前分钟 / 此刻」——须走 pushmessage，不能只靠 cron */
export function isFixedSendTimeImmediate(value: unknown, now: Dayjs = beijingNow()): boolean {
  const parsed = parseSendDateTime(value);
  if (!parsed) return false;
  return startOfBeijingMinute(parsed).isSame(startOfBeijingMinute(now));
}

/**
 * 创建流程里是否仍按「此刻即时发」处理。
 * 选「当前分钟」后确认框/接口可能跨分钟；最多滑点 3 分钟仍刷新为当前分钟并走 pushmessage，
 * 避免落成「过去时间 + 停用」再被标已过期。
 */
export function shouldTreatAsImmediateCreate(
  value: unknown,
  now: Dayjs = beijingNow(),
  slipMinutes = 3,
): boolean {
  const parsed = parseSendDateTime(value);
  if (!parsed) return false;
  const selected = startOfBeijingMinute(parsed);
  const current = startOfBeijingMinute(now);
  if (selected.isSame(current) || selected.isAfter(current)) {
    // 未来时间不是「此刻」；仅当前分钟算即时
    return selected.isSame(current);
  }
  const diff = current.diff(selected, 'minute');
  return diff >= 0 && diff <= Math.max(0, slipMinutes);
}

/** 把固定发送时间刷成当前北京分钟（创建即时发前调用） */
export function refreshFixedSendTimeToNow(): string {
  return formatBeijingNow(FIXED_SEND_TIME_FORMAT);
}

/** 一次性任务写入 crontab 的时间字段（平台 / 企业共用；与用户选定时间一致） */
export function buildOneShotCronScheduleFields(fixedSendTime: string): Record<string, string> {
  const display = String(fixedSendTime || '').trim();
  if (!display) return {};
  const m = display.match(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}):(\d{2})/);
  if (!m) return { sendtime: display, repeatend: display };

  return {
    sendtime: display,
    repeatend: display,
    sendmonth: String(Number(m[2])),
    sendday: String(Number(m[3])),
    sendhour: m[4],
    sendminute: m[5],
    sendweek: '*',
  };
}

/** 日期面板快捷项：当前分钟 + 常用延后（不强制晚 1 分钟才能发） */
export function fixedSendTimeShortcuts(): Array<{ text: string; value: () => Date }> {
  return [
    {
      text: '当前分钟',
      value: () => beijingNow().startOf('minute').toDate(),
    },
    {
      text: '5分钟后',
      value: () => beijingNow().add(5, 'minute').toDate(),
    },
    {
      text: '10分钟后',
      value: () => beijingNow().add(10, 'minute').toDate(),
    },
  ];
}

/** ElDatePicker：禁用北京时间今天之前的日期 */
export function disabledBeijingPastDate(date: Date): boolean {
  try {
    if (Number.isNaN(date.getTime())) return false;
    const target = dayjs(date).format('YYYY-MM-DD');
    const today = beijingNow().format('YYYY-MM-DD');
    return target < today;
  } catch {
    return false;
  }
}

/**
 * ElDatePicker datetime：仅禁用「已经过去的分钟」，当前分钟可选（对应「此刻」）。
 */
export function disabledBeijingPastDateTime(date: Date) {
  const now = beijingNow();

  try {
    if (Number.isNaN(date.getTime())) {
      return {
        disabledHours: () => [] as number[],
        disabledMinutes: () => [] as number[],
        disabledSeconds: () => [] as number[],
      };
    }

    const selectedDay = dayjs(date).format('YYYY-MM-DD');
    const today = now.format('YYYY-MM-DD');

    if (selectedDay !== today) {
      return {
        disabledHours: () => [] as number[],
        disabledMinutes: () => [] as number[],
        disabledSeconds: () => [] as number[],
      };
    }

    const currentHour = now.hour();
    const currentMinute = now.minute();

    return {
      disabledHours: () => Array.from({ length: currentHour }, (_, index) => index),
      disabledMinutes: (hour: number) => {
        if (hour === currentHour) {
          return Array.from({ length: currentMinute }, (_, index) => index);
        }
        if (hour < currentHour) {
          return Array.from({ length: 60 }, (_, index) => index);
        }
        return [];
      },
      disabledSeconds: () => [] as number[],
    };
  } catch {
    return {
      disabledHours: () => [] as number[],
      disabledMinutes: () => [] as number[],
      disabledSeconds: () => [] as number[],
    };
  }
}

/** 列表/详情展示用：取任务的发送时间字段 */
export function resolveTaskSendTimeDisplay(row: {
  fixedSendTime?: string;
  sendTime?: string;
  repeatCycle?: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
}): string {
  if (row.repeatCycle && row.repeatCycle !== '不重复') {
    const next = computeNextRepeatSendTime({
      repeatCycle: row.repeatCycle,
      repeatSendTime: row.repeatSendTime || '09:00',
      repeatWeekday: row.repeatWeekday ?? 5,
      repeatMonthDay: row.repeatMonthDay ?? 15,
      repeatEndDate: row.repeatEndDate || '',
      repeatEndWeek: row.repeatEndWeek || '',
      repeatEndMonth: row.repeatEndMonth || '',
    });
    // 重复已结束：不要回退成「09:00」造成「下次 09:00」假象
    return next || '';
  }
  return row.fixedSendTime || row.sendTime || '';
}
