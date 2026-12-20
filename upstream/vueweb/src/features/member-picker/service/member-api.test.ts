import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchOrgDeptTree, fetchOrgMembers } from '@/service/api/org';
import { fetchDepartmentPickerData } from '@/features/department-picker/service/department-api';
import type { PickerMember } from '../types';
import {
  canNewlySelectMember,
  fetchMemberPickerData,
  queryFilteredMembers,
  syncMemberPickerCache,
} from './member-api';

vi.mock('@/utils/storage', () => ({ localStg: { get: () => null } }));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({ userInfo: { userId: '', mobile: '' } }),
}));

vi.mock('@/service/api/org', () => ({
  fetchOrgDeptTree: vi.fn(),
  fetchOrgMembers: vi.fn(),
  fromApiPermissionLevel: vi.fn(() => 'employee'),
}));

const sampleMembers: PickerMember[] = [
  {
    id: '1',
    name: '张三',
    jobNo: 'A001',
    department: '人事部',
    orgId: 'd1',
    permissionRole: 'employee',
    status: 'normal',
  },
  {
    id: '2',
    name: '李四',
    jobNo: 'A002',
    department: '人事部',
    orgId: 'd1',
    permissionRole: 'employee',
    status: 'normal',
  },
  {
    id: '3',
    name: '王五',
    jobNo: 'B001',
    department: '生产部',
    orgId: 'd2',
    permissionRole: 'employee',
    status: 'normal',
  },
];

describe('queryFilteredMembers', () => {
  beforeEach(() => {
    syncMemberPickerCache({
      orgTree: [
        { id: 'd1', name: '人事部' },
        { id: 'd2', name: '生产部' },
      ],
      members: sampleMembers,
    });
  });

  it('returns all members under current org filter across pages', () => {
    const filtered = queryFilteredMembers({ orgId: 'd1' });
    expect(filtered.map((member) => member.id)).toEqual(['1', '2']);
  });

  it('respects allowedMemberIds when selecting all filtered members', () => {
    const filtered = queryFilteredMembers({ allowedMemberIds: ['2', '3'] });
    expect(filtered.map((member) => member.id)).toEqual(['2', '3']);
  });

  it('blocks newly selecting a frozen member only when the scene asks for it', () => {
    expect(canNewlySelectMember({ status: 'frozen' }, true)).toBe(false);
    expect(canNewlySelectMember({ status: 'normal' }, true)).toBe(true);
    expect(canNewlySelectMember({ status: 'frozen' }, false)).toBe(true);
  });

  it('matches all space-separated keywords', () => {
    const filtered = queryFilteredMembers({ keyword: '张 A001' });
    expect(filtered.map((member) => member.id)).toEqual(['1']);
  });
});

describe('picker initialization request sharing', () => {
  it('shares data across field scopes, including member pagination and department controls', async () => {
    vi.mocked(fetchOrgDeptTree).mockResolvedValue([{ id: 10, name: '部门', children: [] }] as any);
    vi.mocked(fetchOrgMembers).mockImplementation(async (params) => ({
      items: Array.from({ length: params.page === 1 ? 100 : 1 }, (_, index) => ({
        id: (params.page ?? 1) * 100 + index,
        display_name: '成员',
        departments: [],
      })) as any,
      total: 101,
      page: params.page ?? 1,
      page_size: 100,
    }));
    vi.mocked(fetchOrgDeptTree).mockClear();
    vi.mocked(fetchOrgMembers).mockClear();
    const results = await Promise.all([
      fetchMemberPickerData({ scene: 'field-1', scope: 'all_members' }),
      fetchMemberPickerData({ scene: 'field-2', scope: 'custom' }),
      fetchMemberPickerData({ scene: 'field-3', scope: 'by_department_field' }),
      fetchDepartmentPickerData({ scene: 'field-4', scope: 'current' }),
    ]);
    expect(fetchOrgDeptTree).toHaveBeenCalledTimes(1);
    expect(fetchOrgMembers).toHaveBeenCalledTimes(2);
    expect((results[0] as { members: PickerMember[] }).members).toHaveLength(101);
  });
});
