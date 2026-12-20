/**
 * 表单日期提醒的重复周期（overlay 新增测试，补丁 99n-form-remind-repeat.mjs）。
 * 跑法：npx tsx --test src/views/message-service/shared/form-remind-repeat.test.ts（打过补丁的 vueweb 下）
 */
import assert from 'node:assert/strict';
import test from 'node:test';
import dayjs from 'dayjs';
import { isRepeatScheduleEnded, needsAutoStopEndedRepeat } from './stop-ended-repeat-tasks';

const at = (hours: number) => dayjs().add(hours, 'hour').format('YYYY-MM-DD HH:mm');

test('表单日期提醒：结束时间没到就不算结束（哪怕固定时刻推算不出下一次）', () => {
  for (const repeatCycle of ['每天', '每周', '每两周', '每月', '每年']) {
    const row = { id: '1', remindType: 'form_datetime', repeatCycle, repeatSendTime: '00:00', repeatEndDate: at(30) };
    assert.equal(isRepeatScheduleEnded(row), false, repeatCycle);
    assert.equal(needsAutoStopEndedRepeat(row), false, repeatCycle);
  }
});

test('表单日期提醒：过了结束时间才停用', () => {
  const row = { id: '1', remindType: 'form_datetime', repeatCycle: '每两周', repeatEndDate: at(-30) };
  assert.equal(isRepeatScheduleEnded(row), true);
  assert.equal(needsAutoStopEndedRepeat({ ...row, taskStatus: 'disabled' }), false);
});

test('自定义时间、只提醒一次不受影响', () => {
  assert.equal(isRepeatScheduleEnded({ id: '1', remindType: 'form_datetime', repeatCycle: '不重复' }), false);
  const past = dayjs().subtract(3, 'day').format('YYYY-MM-DD');
  assert.equal(
    isRepeatScheduleEnded({ id: '1', remindType: 'custom_time', repeatCycle: '每天', repeatSendTime: '09:00', repeatEndDate: past }),
    true,
  );
});
