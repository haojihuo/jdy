import { describe, expect, it } from 'vitest';
import {
  INITIATED_TABS,
  initiatedActionHint,
  initiatedEndedNodeName,
  initiatedTabOf,
} from './initiated-tabs';

/** 后端实例状态的全集，改这里之前先确认 ApprovalInstanceStatus 也跟着改了 */
const ALL_STATUSES = [
  'running',
  'approved',
  'rejected',
  'revoked',
  'cancelled',
  'paused',
  'returned',
];

describe('initiatedTabOf', () => {
  it('在别人手上的归审批中', () => {
    expect(initiatedTabOf('running')).toBe('running');
  });

  it('退回和暂停都要发起人动手，归待我处理', () => {
    expect(initiatedTabOf('returned')).toBe('mine');
    expect(initiatedTabOf('paused')).toBe('mine');
  });

  it('四种终态合成已结束，靠状态徽标再分彼此', () => {
    expect(initiatedTabOf('approved')).toBe('done');
    expect(initiatedTabOf('rejected')).toBe('done');
    expect(initiatedTabOf('revoked')).toBe('done');
    expect(initiatedTabOf('cancelled')).toBe('done');
  });

  it('每种状态都落得进某一格，不会只在全部里露面', () => {
    const keys = INITIATED_TABS.map((t) => t.key);
    for (const status of ALL_STATUSES) expect(keys).toContain(initiatedTabOf(status));
  });

  it('没见过的状态当成还没走完，不埋进已结束', () => {
    expect(initiatedTabOf('draft')).toBe('running');
    expect(initiatedTabOf('')).toBe('running');
  });
});

describe('initiatedActionHint', () => {
  it('退回和暂停各自说清怎么办', () => {
    expect(initiatedActionHint('returned')).toBe('已退回，改完可重新提交');
    expect(initiatedActionHint('paused')).toBe('流程卡住，需撤回后重新发起');
  });

  it('不用发起人动手的不啰嗦', () => {
    expect(initiatedActionHint('running')).toBe('');
    expect(initiatedActionHint('approved')).toBe('');
  });
});

describe('initiatedEndedNodeName', () => {
  it('离开节点后的状态都有说法', () => {
    for (const status of ALL_STATUSES.filter((s) => s !== 'running')) {
      expect(initiatedEndedNodeName(status)).not.toBe('');
    }
  });

  it('审批中不该走到这条兜底', () => {
    expect(initiatedEndedNodeName('running')).toBe('');
  });
});
