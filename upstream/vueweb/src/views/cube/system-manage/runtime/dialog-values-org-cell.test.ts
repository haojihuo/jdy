import { describe, expect, it, vi } from 'vitest';
import { formatDialogValueForTable } from './dialog-values';

// 组织字段工具会连带引入请求实例与 store，测试环境里只需要其中的 normalize 纯函数
vi.mock('@/service/api/org', () => ({
  fetchOrgMembers: vi.fn(),
}));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({ userInfo: { userId: '', mobile: '' } }),
}));

function format(type: string, value: unknown): string | number {
  return formatDialogValueForTable(type, value, () => '');
}

describe('列表单元格：成员/部门字段展示', () => {
  it('单选拿到对象或名称串都能显示名称', () => {
    expect(format('member_picker', { id: '1', name: 'vve' })).toBe('vve');
    expect(format('member_picker', 'vve')).toBe('vve');
    expect(format('department_picker', { id: '9', name: '技术a' })).toBe('技术a');
    expect(format('department_picker', '技术a')).toBe('技术a');
  });

  it('多选拿到对象数组时拼接名称', () => {
    expect(
      format('member_multi', [
        { id: '1', name: 'vvd' },
        { id: '2', name: 'vvc' },
      ]),
    ).toBe('vvd, vvc');
    expect(
      format('department_multi', [
        { id: '8', name: '技术b' },
        { id: '9', name: 'go开发组' },
      ]),
    ).toBe('技术b, go开发组');
  });

  it('多选拿到列表行里已格式化的名称串时原样透出', () => {
    expect(format('member_multi', 'vvd, vvc')).toBe('vvd, vvc');
    expect(format('department_multi', '技术b, go开发组')).toBe('技术b, go开发组');
  });

  it('多选拿到 JSON 数组串时解析出名称，不把原始 JSON 显示到单元格', () => {
    expect(format('member_multi', '[{"id":"1","name":"vvd"},{"id":"2","name":"vvc"}]')).toBe(
      'vvd, vvc',
    );
    expect(format('department_multi', '[{"id":"8","name":"技术b"}]')).toBe('技术b');
  });

  it('多选为空值时返回空串', () => {
    expect(format('member_multi', [])).toBe('');
    expect(format('member_multi', '')).toBe('');
    expect(format('member_multi', '   ')).toBe('');
    expect(format('member_multi', null)).toBe('');
    expect(format('member_multi', undefined)).toBe('');
    expect(format('department_multi', [])).toBe('');
    expect(format('department_multi', null)).toBe('');
  });
});
