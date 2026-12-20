import { describe, expect, it } from 'vitest';
import { approvalRecordKey, findApprovalRecord } from './record-key';

describe('approvalRecordKey', () => {
  it('同一记录编号在不同应用下不是同一条', () => {
    expect(approvalRecordKey(10, 2)).toBe('10:2');
    expect(approvalRecordKey(2, 2)).toBe('2:2');
    expect(approvalRecordKey(10, 2)).not.toBe(approvalRecordKey(2, 2));
  });

  it('按应用和记录编号找回被点中的那一条', () => {
    const rows = [
      { id: 2, system_id: 10, title: 'QA-C-采购申请-20261101' },
      { id: 2, system_id: 2, title: 'dot 测试申请单' },
    ];

    expect(findApprovalRecord(rows, '10:2')?.title).toBe('QA-C-采购申请-20261101');
    expect(findApprovalRecord(rows, '2:2')?.title).toBe('dot 测试申请单');
  });
});
