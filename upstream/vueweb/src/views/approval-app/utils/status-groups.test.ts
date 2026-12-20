import { describe, expect, it } from 'vitest';
import { INITIATED_TABS } from './initiated-tabs';
import {
  STATUS_GROUP_LABEL,
  STATUS_GROUP_TABS,
  approvalStatusGroupOf,
  matchesStatusGroupTab,
} from './status-groups';

describe('approvalStatusGroupOf', () => {
  it('四种终态归已结束', () => {
    for (const status of ['approved', 'rejected', 'revoked', 'cancelled']) {
      expect(approvalStatusGroupOf(status)).toBe('done');
    }
  });

  it('在走的和卡住的都归审批中', () => {
    for (const status of ['running', 'returned', 'paused']) {
      expect(approvalStatusGroupOf(status)).toBe('running');
    }
  });

  it('没见过的状态当成还没走完，不埋进已结束', () => {
    expect(approvalStatusGroupOf('draft')).toBe('running');
    expect(approvalStatusGroupOf('')).toBe('running');
  });
});

describe('matchesStatusGroupTab', () => {
  it('全部不筛', () => {
    expect(matchesStatusGroupTab('rejected', 'all')).toBe(true);
    expect(matchesStatusGroupTab('running', 'all')).toBe(true);
  });

  it('其余按分组对上才留', () => {
    expect(matchesStatusGroupTab('returned', 'running')).toBe(true);
    expect(matchesStatusGroupTab('returned', 'done')).toBe(false);
  });
});

describe('分组用词', () => {
  // 各页各写一套的时候，同一件事在这页叫「进行中」在那页叫「审批中」，
  // 「已完成」还同时当过分组名和单条状态名。词表只有一份，这里钉住它。
  it('同一个键在哪一页都是同一个说法', () => {
    const initiated = Object.fromEntries(INITIATED_TABS.map((t) => [t.key, t.label]));
    const group = Object.fromEntries(STATUS_GROUP_TABS.map((t) => [t.key, t.label]));

    expect(initiated.all).toBe(group.all);
    expect(initiated.running).toBe(group.running);
    expect(initiated.done).toBe(group.done);
  });

  it('分组名不占用单条状态的说法', () => {
    // 已完成只指审批通过这一种终态，拿它当分组名就同时指了「通过了」和「结束了」
    expect(Object.values(STATUS_GROUP_LABEL)).not.toContain('已完成');
    expect(Object.values(STATUS_GROUP_LABEL)).not.toContain('进行中');
  });
});
