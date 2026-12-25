import { describe, expect, it, vi } from 'vitest';
import { formatDialogValueForTable } from './dialog-values';

// 组织字段工具会连带引入请求实例与 store，测试环境里用不到
vi.mock('@/service/api/org', () => ({
  fetchOrgMembers: vi.fn(),
}));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({ userInfo: { userId: '', mobile: '' } }),
}));

function format(value: unknown): string | number {
  return formatDialogValueForTable('select_data', value, () => '');
}

const recordA = { mongoInstanceId: 'a', displaySnapshot: { 商品名称: '字段值A' } };
const recordB = { mongoInstanceId: 'b', displaySnapshot: { 商品名称: '字段值B' } };

describe('列表单元格：选择数据字段展示', () => {
  it('单条存值取展示快照里的首个非空字段', () => {
    expect(format(recordA)).toBe('字段值A');
    expect(format(JSON.stringify(recordA))).toBe('字段值A');
  });

  it('没有展示快照但已关联实例时给出占位文案', () => {
    expect(format({ mongoInstanceId: 'a' })).toBe('已选择');
  });

  it('历史多选存值（items 包裹）仍能读出首条，不再受影响', () => {
    expect(format({ multiple: true, items: [recordA, recordB] })).toBe('字段值A');
    expect(format(JSON.stringify({ multiple: true, items: [recordA, recordB] }))).toBe('字段值A');
  });

  it('历史多选存值为裸数组时取首条，不会栈溢出', () => {
    expect(() => format([recordA, recordB])).not.toThrow();
    expect(format([recordA, recordB])).toBe('字段值A');
    expect(format(JSON.stringify([recordA, recordB]))).toBe('字段值A');
  });

  it('空值与空集合返回空串', () => {
    expect(format(null)).toBe('');
    expect(format(undefined)).toBe('');
    expect(format('')).toBe('');
    expect(format([])).toBe('');
    expect(format(JSON.stringify([]))).toBe('');
  });
});
