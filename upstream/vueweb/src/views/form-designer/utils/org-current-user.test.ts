import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { OrgMemberDto } from '@/service/api/org';
import { resolveCurrentDepartmentRef } from './department-field-utils';
import { buildMemberRefFromOrgMember, resolveCurrentMemberRef } from './member-field-utils';

const authState = vi.hoisted(() => ({
  userId: '1001',
  mobile: '13800000001',
}));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({
    userInfo: {
      userId: authState.userId,
      mobile: authState.mobile,
    },
  }),
}));

const fetchOrgMembersMock = vi.hoisted(() => vi.fn());

vi.mock('@/service/api/org', () => ({
  fetchOrgMembers: fetchOrgMembersMock,
}));

describe('org current user defaults', () => {
  beforeEach(() => {
    authState.userId = '1001';
    authState.mobile = '13800000001';
    fetchOrgMembersMock.mockReset();
  });

  it('resolves current member and department from org members api', async () => {
    fetchOrgMembersMock.mockResolvedValue({
      items: [
        {
          id: 501,
          user_id: 1001,
          display_name: '张三',
          primary_dept_id: 88,
          primary_department_name: '研发部',
        },
      ],
      total: 1,
      page: 1,
      page_size: 20,
    });

    await expect(resolveCurrentMemberRef()).resolves.toEqual({ id: '501', name: '张三' });
    await expect(resolveCurrentDepartmentRef()).resolves.toEqual({ id: '88', name: '研发部' });
    expect(fetchOrgMembersMock).toHaveBeenCalledWith({
      keyword: '13800000001',
      page: 1,
      page_size: 20,
    });
  });

  it('returns null when auth user id is missing', async () => {
    authState.userId = '';
    await expect(resolveCurrentMemberRef()).resolves.toBeNull();
    expect(fetchOrgMembersMock).not.toHaveBeenCalled();
  });

  it('prefers candidate pool member matched by normalized phone when org id differs', () => {
    const ref = buildMemberRefFromOrgMember(
      {
        id: 501,
        user_id: 1001,
        display_name: '张三',
        mobile: '13800000001',
      } as OrgMemberDto,
      [
        {
          id: '9001',
          name: '张三',
          jobNo: '',
          department: '人事部',
          orgId: '88',
          permissionRole: 'employee',
          status: 'normal',
          phone: '138 0000 0001',
        },
      ],
    );

    expect(ref).toEqual({ id: '9001', name: '张三' });
  });

  it('does not map current user to wrong pool member when member id equals auth user_id', () => {
    const ref = buildMemberRefFromOrgMember(
      {
        id: 501,
        user_id: 1234,
        display_name: '李子涵轩',
        mobile: '18722061754',
      } as OrgMemberDto,
      [
        {
          id: '1234',
          name: '韩杰',
          jobNo: '',
          department: '研发部',
          orgId: '10',
          permissionRole: 'employee',
          status: 'normal',
          phone: '13900000000',
        },
        {
          id: '501',
          name: '李子涵轩',
          jobNo: 'A01203',
          department: '人事部',
          orgId: '88',
          permissionRole: 'super_admin',
          status: 'normal',
          phone: '187 2206 1754',
        },
      ],
    );

    expect(ref).toEqual({ id: '501', name: '李子涵轩' });
  });
});
