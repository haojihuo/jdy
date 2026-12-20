import assert from 'node:assert/strict';
import test from 'node:test';
import type { PickerMember } from '@/features/member-picker';
import { hydrateFilterConditionNames } from './filter-condition-name-hydration';

test('提交人筛选按 IAM ID 回显，不误用同号平台账号', () => {
  const members: PickerMember[] = [
    {
      id: '1',
      name: '超级管理员',
      platformUserId: 216,
      jobNo: '',
      department: '',
      orgId: '',
      permissionRole: 'superAdmin',
      status: 'normal',
    },
    {
      id: '9',
      name: '其他成员',
      platformUserId: 1,
      jobNo: '',
      department: '',
      orgId: '',
      permissionRole: 'employee',
      status: 'normal',
    },
  ];
  const conditions = hydrateFilterConditionNames(
    [
      {
        fieldLabel: '提交人',
        fieldType: 'member',
        operator: 'eq',
        value: '',
        memberRefs: [{ id: '1', name: '1' }],
      },
      { fieldLabel: '更新时间', fieldType: 'datetime', operator: 'eq', value: '2026-11-07' },
    ],
    members,
    new Map(),
  );

  assert.equal(conditions[0]?.memberRefs?.[0]?.name, '超级管理员');
  assert.equal(conditions[0]?.memberRefs?.[0]?.id, '1');
  assert.equal(conditions[1]?.value, '2026-11-07');
});

test('复用编辑时只补成员名称，保留筛选条件的字段和成员 ID', () => {
  const conditions = hydrateFilterConditionNames(
    [
      {
        id: 'condition-1',
        fieldKey: '__fixed:created_by',
        memberRefs: [{ id: '1', name: '1' }],
      },
    ],
    [
      {
        id: '1',
        name: '超级管理员',
        platformUserId: 216,
        jobNo: '',
        department: '',
        orgId: '',
        permissionRole: 'superAdmin',
        status: 'normal',
      },
    ],
    new Map(),
  );

  assert.equal(conditions[0]?.id, 'condition-1');
  assert.equal(conditions[0]?.memberRefs?.[0]?.id, '1');
  assert.equal(conditions[0]?.memberRefs?.[0]?.name, '超级管理员');
});
