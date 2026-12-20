import { describe, expect, it, vi } from 'vitest';
import { fetchOrgMembers } from '@/service/api/org';
import { fetchCurrentOrgMember, resolveCurrentDepartmentRef } from './department-field-utils';

vi.mock('@/utils/storage', () => ({ localStg: { get: () => null } }));
vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({ userInfo: { userId: '7', mobile: '13800000000' } }),
}));
vi.mock('@/service/api/org', () => ({ fetchOrgMembers: vi.fn() }));

describe('current organization member', () => {
  it('shares one identity lookup across all member and department fields', async () => {
    const me = { id: 101, user_id: 7, primary_dept_id: 10, primary_department_name: '部门' };
    vi.mocked(fetchOrgMembers).mockResolvedValue({ items: [me], total: 1 } as any);
    const members = Array.from({ length: 10 }, () => fetchCurrentOrgMember());
    const departments = Array.from({ length: 10 }, () => resolveCurrentDepartmentRef());
    expect(await Promise.all(members)).toEqual(Array(10).fill(me));
    expect(await Promise.all(departments)).toEqual(Array(10).fill({ id: '10', name: '部门' }));
    expect(fetchOrgMembers).toHaveBeenCalledTimes(1);
    // 已完成的身份不永久缓存，重新打开表单可获取调部门后的最新信息。
    await fetchCurrentOrgMember();
    expect(fetchOrgMembers).toHaveBeenCalledTimes(2);
  });

  it('preserves the paginated fallback when phone search misses', async () => {
    vi.mocked(fetchOrgMembers).mockReset();
    const me = { id: 101, user_id: 7 };
    vi.mocked(fetchOrgMembers).mockImplementation(
      async (params) =>
        ({
          items: params.keyword || params.page === 1 ? [] : [me],
          total: 101,
        }) as any,
    );
    const result = await Promise.all([fetchCurrentOrgMember(), fetchCurrentOrgMember()]);
    expect(result).toEqual([me, me]);
    expect(fetchOrgMembers).toHaveBeenCalledTimes(3);
    expect(fetchOrgMembers).toHaveBeenLastCalledWith({ page: 2, page_size: 100 });
  });
});
