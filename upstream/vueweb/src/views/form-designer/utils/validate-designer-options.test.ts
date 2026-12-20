import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { FieldSchema, FieldType } from '../types/schema';
import { findInvalidMemberDepartmentScope } from './validate-designer-options';

function field(id: string, type: FieldType, overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id,
    label: overrides.label ?? id,
    type,
    span: '1/2',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
    ...overrides,
  };
}

function member(
  id: string,
  type: 'member_picker' | 'member_multi',
  settings: { scope: string; relatedDepartmentFieldId?: string; label?: string },
): FieldSchema {
  return field(id, type, {
    label: settings.label ?? '负责人',
    specialSettings: {
      scope: settings.scope,
      ...(settings.relatedDepartmentFieldId === undefined
        ? {}
        : { relatedDepartmentFieldId: settings.relatedDepartmentFieldId }),
    },
  });
}

test('rejects an empty or whitespace department link for single and multi member fields', () => {
  const empty = findInvalidMemberDepartmentScope([
    member('member_single', 'member_picker', {
      scope: 'by_department_field',
      relatedDepartmentFieldId: '',
    }),
  ]);
  assert.deepEqual(empty, {
    fieldId: 'member_single',
    message: '「负责人」请选择有效的关联部门控件。',
  });

  const blank = findInvalidMemberDepartmentScope([
    member('member_multi', 'member_multi', {
      scope: 'by_department_field',
      relatedDepartmentFieldId: '   ',
      label: '参与人',
    }),
  ]);
  assert.equal(blank?.fieldId, 'member_multi');
  assert.equal(blank?.message, '「参与人」请选择有效的关联部门控件。');

  const missingKey = findInvalidMemberDepartmentScope([
    member('member_missing', 'member_picker', { scope: 'by_department_field' }),
  ]);
  assert.equal(missingKey?.fieldId, 'member_missing');
});

test('rejects a deleted field and a field that is not a department control', () => {
  const deleted = findInvalidMemberDepartmentScope([
    member('owner', 'member_picker', {
      scope: 'by_department_field',
      relatedDepartmentFieldId: 'dept_gone',
      label: '负责人',
    }),
    field('name', 'input_text'),
  ]);
  assert.equal(deleted?.fieldId, 'owner');

  const wrongType = findInvalidMemberDepartmentScope([
    field('name', 'input_text', { label: '姓名' }),
    member('crew', 'member_multi', {
      scope: 'by_department_field',
      relatedDepartmentFieldId: 'name',
      label: '协作人',
    }),
  ]);
  assert.equal(wrongType?.fieldId, 'crew');
  assert.equal(wrongType?.message, '「协作人」请选择有效的关联部门控件。');
});

test('accepts a department single-select or multi-select anywhere in the form tree', () => {
  const deptSingle = field('dept_one', 'department_picker', { label: '所属部门' });
  const deptMulti = field('dept_many', 'department_multi', { label: '参与部门' });
  assert.equal(
    findInvalidMemberDepartmentScope([
      deptSingle,
      member('owner', 'member_picker', {
        scope: 'by_department_field',
        relatedDepartmentFieldId: 'dept_one',
      }),
    ]),
    undefined,
  );
  assert.equal(
    findInvalidMemberDepartmentScope([
      deptMulti,
      member('crew', 'member_multi', {
        scope: 'by_department_field',
        relatedDepartmentFieldId: 'dept_many',
        label: '协作人',
      }),
    ]),
    undefined,
  );
});

test('checks nested member controls and resolves the department field from the full tree', () => {
  const dept = field('dept_one', 'department_picker', { label: '所属部门' });
  const nestedMember = member('line_owner', 'member_picker', {
    scope: 'by_department_field',
    relatedDepartmentFieldId: 'dept_one',
    label: '行负责人',
  });
  const form = [
    dept,
    field('detail', 'subform', {
      label: '明细',
      children: [
        field('pages', 'tabs', {
          label: '标签页',
          children: [nestedMember],
        }),
      ],
    }),
  ];
  assert.equal(findInvalidMemberDepartmentScope(form), undefined);

  nestedMember.specialSettings.relatedDepartmentFieldId = 'missing';
  assert.deepEqual(findInvalidMemberDepartmentScope(form), {
    fieldId: 'line_owner',
    message: '「行负责人」请选择有效的关联部门控件。',
  });
});

test('ignores member fields that do not use a department field scope', () => {
  const fields = [
    member('all', 'member_picker', { scope: 'all_members', relatedDepartmentFieldId: '' }),
    member('custom', 'member_multi', {
      scope: 'custom',
      relatedDepartmentFieldId: '   ',
      label: '指定成员',
    }),
    field('dept', 'department_picker'),
  ];
  assert.equal(findInvalidMemberDepartmentScope(fields), undefined);
});
