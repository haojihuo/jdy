/**
 * 周期任务 repeatend 已过后：前端展示「重复已结束」，但 crontab 若仍认 status=启用会继续发。
 * 列表加载时自动停用这类任务（平台/企业共用）。
 */
import { isRepeatCycleActive } from './repeat-rule';
import { isTaskSendScheduleExpired } from './repeat-schedule';
import { isSendTimeInPast } from './send-time'; // jdy2-repeat: import

export type RepeatEndGuardRow = {
  id: string;
  title?: string;
  taskStatus?: string;
  remindType?: string; // jdy2-repeat: remind type
  repeatCycle?: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
};

export function isRepeatScheduleEnded(row: RepeatEndGuardRow): boolean {
  if (!isRepeatCycleActive(row.repeatCycle || '')) return false;
  // jdy2-repeat: form date ends by end time —— 发送时刻跟着单据日期走，不能按固定发送时间推算
  if (row.remindType === 'form_datetime') {
    return Boolean(row.repeatEndDate) && isSendTimeInPast(row.repeatEndDate);
  }
  return isTaskSendScheduleExpired({
    repeatCycle: row.repeatCycle,
    repeatSendTime: row.repeatSendTime,
    repeatWeekday: row.repeatWeekday,
    repeatMonthDay: row.repeatMonthDay,
    repeatEndDate: row.repeatEndDate,
    repeatEndWeek: row.repeatEndWeek,
    repeatEndMonth: row.repeatEndMonth,
  });
}

/** 仍启用且周期已结束 → 需要自动停用 */
export function needsAutoStopEndedRepeat(row: RepeatEndGuardRow): boolean {
  if (row.taskStatus === 'disabled') return false;
  return isRepeatScheduleEnded(row);
}

export async function autoStopEndedRepeatTasks(params: {
  rows: RepeatEndGuardRow[];
  stopTask: (id: string) => Promise<boolean>;
  onStopped?: (id: string) => void;
  concurrency?: number;
}): Promise<number> {
  const targets = params.rows.filter(needsAutoStopEndedRepeat);
  if (!targets.length) return 0;

  const concurrency = Math.max(1, Math.min(params.concurrency ?? 3, 5));
  const results = await Promise.all(
    Array.from({ length: concurrency }, async (_, workerIndex) => {
      let localStopped = 0;
      for (let index = workerIndex; index < targets.length; index += concurrency) {
        const row = targets[index];
        if (!row) {
          // no-op
        } else {
          // 有意按 worker 串行：限制并发，避免一次打爆 crontab
          // eslint-disable-next-line no-await-in-loop -- worker 内串行停用
          const ok = await params.stopTask(row.id);
          if (ok) {
            localStopped += 1;
            params.onStopped?.(row.id);
          }
        }
      }
      return localStopped;
    }),
  );

  return results.reduce((sum, n) => sum + n, 0);
}
