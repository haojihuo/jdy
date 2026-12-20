import { describe, expect, it, vi } from 'vitest';
import type { PickerMember } from '@/features/member-picker';
import type { FieldSchema } from '../types/schema';
import {
  MEMBER_RELATED_DEPARTMENT_MISSING_HINT,
  buildMemberPickerOpenOptions,
  filterMembersByAllowSelf,
  filterMembersByFieldScope,
  filterOrgTreeByDepartmentRefs,
  getMemberScopeEmptyHint,
  isAllowSelfEnabled,
  isRelatedDepartmentFieldMissing,
} from './member-field-utils';

vi.mock('@/utils/storage', () => ({ localStg: { get: () => null } }));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({
    userInfo: { userId: '', mobile: '' },
  }),
}));

vi.mock('@/service/api/org', () => ({
  fetchOrgMembers: vi.fn(),
}));

const sampleMembers: PickerMember[] = [
  {
    id: '501',
    name: '张三',
    jobNo: 'A001',
    department: '人事部',
    orgId: '88',
    permissionRole: 'employee',
    status: 'normal',
  },
  {
    id: '502',
    name: '李四',
    jobNo: 'A002',
    department: '研发部',
    orgId: '10',
    permissionRole: 'employee',
    status: 'normal',
  },
];

describe('member allowSelf scope', () => {
  it('treats allowSelf as enabled by default', () => {
    expect(isAllowSelfEnabled({})).toBe(true);
    expect(isAllowSelfEnabled({ allowSelf: true })).toBe(true);
  });

  it('excludes current member when allowSelf is disabled', () => {
    const filtered = filterMembersByAllowSelf(sampleMembers, false, '501');
    expect(filtered.map((member) => member.id)).toEqual(['502']);
  });

  it('filters all_members scope without current user in dropdown pool', () => {
    const filtered = filterMembersByFieldScope(sampleMembers, {
      specialSettings: { scope: 'all_members', allowSelf: false },
      currentMemberId: '501',
    });
    expect(filtered.map((member) => member.id)).toEqual(['502']);
  });

  it('passes narrowed allowedMemberIds to picker when allowSelf is disabled', () => {
    const options = buildMemberPickerOpenOptions({
      specialSettings: { scope: 'all_members', allowSelf: false },
      scopedCandidates: [sampleMembers[1]],
    });
    expect(options.allowedMemberIds).toEqual(['502']);
  });
});

describe('member department linkage org tree', () => {
  const orgTree = [
    {
      id: '1',
      name: '盛世安泰科技',
      children: [
        { id: '2', name: '人事部', children: [{ id: '3', name: '招聘组' }] },
        { id: '4', name: '生产部', children: [{ id: '5', name: 'A车间' }] },
      ],
    },
  ];

  it('filters org tree to linked department subtree only', () => {
    const filtered = filterOrgTreeByDepartmentRefs(orgTree, [{ id: '2', name: '人事部' }]);
    expect(filtered).toEqual([
      {
        id: '2',
        name: '人事部',
        children: [{ id: '3', name: '招聘组' }],
      },
    ]);
  });

  it('passes scoped org tree when opening picker by department field', () => {
    const options = buildMemberPickerOpenOptions({
      specialSettings: {
        scope: 'by_department_field',
        relatedDepartmentFieldId: 'dept_field',
      },
      formModel: {
        dept_field: { id: '2', name: '人事部' },
      },
      dialogFields: [{ key: 'dept_field', schemaFieldId: 'dept_field' }],
      orgTree,
      scopedCandidates: [sampleMembers[0]],
    });
    expect(options.scopeOrgTree).toEqual([
      {
        id: '2',
        name: '人事部',
        children: [{ id: '3', name: '招聘组' }],
      },
    ]);
  });
});

describe('isRelatedDepartmentFieldMissing', () => {
  const settings = { scope: 'by_department_field', relatedDepartmentFieldId: 'dept_field' };
  const memberField = { id: 'member_field', type: 'member_picker' } as FieldSchema;
  const deptField = { id: 'dept_field', type: 'department_picker' } as FieldSchema;

  it('reports missing once the linked department field is deleted', () => {
    expect(isRelatedDepartmentFieldMissing(settings, [memberField])).toBe(true);
    expect(
      getMemberScopeEmptyHint({ specialSettings: settings, schemaFields: [memberField] }),
    ).toBe(MEMBER_RELATED_DEPARTMENT_MISSING_HINT);
  });

  it('finds the department field inside containers', () => {
    const tabs = { id: 'tabs', type: 'tabs', children: [deptField] } as unknown as FieldSchema;
    expect(isRelatedDepartmentFieldMissing(settings, [memberField, tabs])).toBe(false);
  });

  it('does not judge without form schema or for other scopes', () => {
    expect(isRelatedDepartmentFieldMissing(settings, [])).toBe(false);
    expect(isRelatedDepartmentFieldMissing(settings, undefined)).toBe(false);
    expect(
      isRelatedDepartmentFieldMissing({ scope: 'all_members', relatedDepartmentFieldId: 'x' }, [
        memberField,
      ]),
    ).toBe(false);
    expect(isRelatedDepartmentFieldMissing({ scope: 'by_department_field' }, [memberField])).toBe(
      false,
    );
  });
});
