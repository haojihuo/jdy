import dayjs, { type Dayjs } from 'dayjs';
import isoWeek from 'dayjs/plugin/isoWeek';
import { beijingNow, parseSendDateTime } from './send-time';
import { type RepeatRuleFields, isRepeatCycleActive } from './repeat-rule';

dayjs.extend(isoWeek);

export type RepeatScheduleFields = Pick<
  RepeatRuleFields,
  | 'repeatCycle'
  | 'repeatSendTime'
  | 'repeatWeekday'
  | 'repeatMonthDay'
  | 'repeatEndDate'
  | 'repeatEndWeek'
  | 'repeatEndMonth'
>;

function parseRepeatClock(repeatSendTime: string): { hour: number; minute: number } {
  const [hourRaw, minuteRaw] = (repeatSendTime || '09:00').split(':');
  const hour = Number(hourRaw);
  const minute = Number(minuteRaw);
  return {
    hour: Number.isFinite(hour) ? hour : 9,
    minute: Number.isFinite(minute) ? minute : 0,
  };
}

/** 业务约定：1=周一 … 7=周日 → dayjs.day()（0=周日） */
function toDayjsWeekday(weekday: number): number {
  return weekday === 7 ? 0 : weekday;
}

function applyClock(base: Dayjs, hour: number, minute: number): Dayjs {
  return base.hour(hour).minute(minute).second(0).millisecond(0);
}

function isDailySlotAllowed(candidate: Dayjs, repeatEndDate: string): boolean {
  if (!repeatEndDate) return true;
  return candidate.format('YYYY-MM-DD') <= repeatEndDate;
}

function isWeeklySlotAllowed(candidate: Dayjs, repeatEndWeek: string): boolean {
  if (!repeatEndWeek) return true;
  const endWeekAnchor = parseSendDateTime(repeatEndWeek);
  if (!endWeekAnchor) return true;
  return !candidate.isAfter(endWeekAnchor.endOf('isoWeek').endOf('day'));
}

function isMonthlySlotAllowed(candidate: Dayjs, repeatEndMonth: string): boolean {
  if (!repeatEndMonth) return true;
  return candidate.format('YYYY-MM') <= repeatEndMonth;
}

function findNextDailySend(fields: RepeatScheduleFields, now: Dayjs): Dayjs | null {
  const { hour, minute } = parseRepeatClock(fields.repeatSendTime);
  let candidate = applyClock(now, hour, minute);
  if (!candidate.isAfter(now)) {
    candidate = candidate.add(1, 'day');
  }
  if (!isDailySlotAllowed(candidate, fields.repeatEndDate)) return null;
  return candidate;
}

function findNextWeeklySend(fields: RepeatScheduleFields, now: Dayjs): Dayjs | null {
  const { hour, minute } = parseRepeatClock(fields.repeatSendTime);
  const targetDow = toDayjsWeekday(fields.repeatWeekday ?? 5);
  let candidate = applyClock(now.startOf('day'), hour, minute);
  let daysToAdd = (targetDow - candidate.day() + 7) % 7;
  if (daysToAdd === 0 && !candidate.isAfter(now)) {
    daysToAdd = 7;
  }
  candidate = candidate.add(daysToAdd, 'day');
  if (!isWeeklySlotAllowed(candidate, fields.repeatEndWeek)) return null;
  return candidate;
}

function findNextMonthlySend(fields: RepeatScheduleFields, now: Dayjs): Dayjs | null {
  const { hour, minute } = parseRepeatClock(fields.repeatSendTime);
  const targetDay = fields.repeatMonthDay ?? 15;

  // 与常见 cron「无此日则本月跳过」对齐，不再把 31 号压成月末（审查 P1-SCHED-01）
  for (let monthOffset = 0; monthOffset < 24; monthOffset += 1) {
    const monthStart = now.startOf('month').add(monthOffset, 'month');
    if (targetDay <= monthStart.daysInMonth()) {
      const candidate = applyClock(monthStart.date(targetDay), hour, minute);
      if (candidate.isAfter(now)) {
        if (!isMonthlySlotAllowed(candidate, fields.repeatEndMonth)) return null;
        return candidate;
      }
    }
  }

  return null;
}

/**
 * 每两周：在「下一目标星期」基础上按 ISO 周奇偶对齐（相对结束周锚点，无锚则相对 epoch）。
 * 注意：crontab 现网仍按「每周」落库，此处仅用于前端「下一批」展示，与引擎可能不一致。
 */
function findNextBiweeklySend(fields: RepeatScheduleFields, now: Dayjs): Dayjs | null {
  const weekly = findNextWeeklySend(
    {
      ...fields,
      repeatCycle: '每周',
      repeatEndWeek: fields.repeatEndWeek || fields.repeatEndDate,
    },
    now,
  );
  if (!weekly) return null;

  const endAnchor = parseSendDateTime(fields.repeatEndWeek || fields.repeatEndDate || '');
  const parityBase = endAnchor ?? dayjs('2020-01-06'); // 固定周一锚，保证奇偶稳定
  const wantEven = parityBase.isoWeek() % 2 === 0;
  let candidate = weekly;
  for (let step = 0; step < 4; step += 1) {
    if ((candidate.isoWeek() % 2 === 0) === wantEven) {
      if (!isWeeklySlotAllowed(candidate, fields.repeatEndWeek || fields.repeatEndDate)) {
        return null;
      }
      return candidate;
    }
    candidate = candidate.add(7, 'day');
  }
  return null;
}

/**
 * 每年：按「月号 + 日」找下一次（月优先取 repeatEndMonth 的月，否则当前月）。
 * crontab 现网映射为每月，此处按真实「每年」算前端下一批。
 */
function findNextYearlySend(fields: RepeatScheduleFields, now: Dayjs): Dayjs | null {
  const { hour, minute } = parseRepeatClock(fields.repeatSendTime);
  const targetDay = fields.repeatMonthDay ?? now.date();
  const monthFromEnd = String(fields.repeatEndMonth || '').match(/^(\d{4})-(\d{2})/);
  const targetMonth = monthFromEnd ? Number(monthFromEnd[2]) - 1 : now.month();
  const endDate = fields.repeatEndDate || '';

  for (let yearOffset = 0; yearOffset < 6; yearOffset += 1) {
    const year = now.year() + yearOffset;
    const monthStart = dayjs().year(year).month(targetMonth).startOf('month');
    if (targetDay <= monthStart.daysInMonth()) {
      const candidate = applyClock(monthStart.date(targetDay), hour, minute);
      if (candidate.isAfter(now)) {
        if (endDate && candidate.format('YYYY-MM-DD') > endDate.slice(0, 10)) return null;
        if (fields.repeatEndMonth && !isMonthlySlotAllowed(candidate, fields.repeatEndMonth)) {
          return null;
        }
        return candidate;
      }
    }
  }
  return null;
}

/** 计算重复任务下一批预计发送时间（北京时间）；无后续批次时返回 null */
export function computeNextRepeatSendTime(
  fields: RepeatScheduleFields,
  now: Dayjs = beijingNow(),
): string | null {
  if (!isRepeatCycleActive(fields.repeatCycle)) return null;

  let candidate: Dayjs | null = null;
  switch (fields.repeatCycle) {
    case '每天':
      candidate = findNextDailySend(fields, now);
      break;
    case '每周':
      candidate = findNextWeeklySend(fields, now);
      break;
    case '每两周':
      candidate = findNextBiweeklySend(fields, now);
      break;
    case '每月':
      candidate = findNextMonthlySend(fields, now);
      break;
    case '每年':
      candidate = findNextYearlySend(fields, now);
      break;
    default:
      return null;
  }

  return candidate ? candidate.format('YYYY-MM-DD HH:mm') : null;
}

/** 页面周期与 crontab 实际落库周期不一致时的说明（每两周/每年） */
export function describeCrontabRepeatMapping(uiRepeatCycle: string): string {
  if (uiRepeatCycle === '每两周') {
    return '页面为每两周；crontab 当前按「每周」调度，真实隔周需引擎支持后生效';
  }
  if (uiRepeatCycle === '每年') {
    return '页面为每年；crontab 当前按「每月」调度，真实逐年需引擎支持后生效';
  }
  return '';
}

/** 任务发送计划是否已无法再次触发（一次性看固定时间，重复看是否还有下一批） */
export function isTaskSendScheduleExpired(row: {
  repeatCycle?: string;
  fixedSendTime?: string;
  sendTime?: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
}): boolean {
  if (isRepeatCycleActive(row.repeatCycle || '')) {
    return (
      computeNextRepeatSendTime({
        repeatCycle: row.repeatCycle || '不重复',
        repeatSendTime: row.repeatSendTime || '09:00',
        repeatWeekday: row.repeatWeekday ?? 5,
        repeatMonthDay: row.repeatMonthDay ?? 15,
        repeatEndDate: row.repeatEndDate || '',
        repeatEndWeek: row.repeatEndWeek || '',
        repeatEndMonth: row.repeatEndMonth || '',
      }) === null
    );
  }

  const fixed = row.fixedSendTime || row.sendTime || '';
  const parsed = parseSendDateTime(fixed);
  if (!parsed) return false;
  // 与列表/详情黄字一致：按「分钟」判断是否已过设定发送时间
  return parsed.startOf('minute').isBefore(beijingNow().startOf('minute'));
}
