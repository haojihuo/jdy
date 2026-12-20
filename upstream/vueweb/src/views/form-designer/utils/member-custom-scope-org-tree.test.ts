import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import type { PickerMember, PickerOrgNode } from '@/features/member-picker';
import {
  customScopePickerLimits,
  pruneOrgTreeToMemberDepartments,
} from './member-custom-scope-org-tree';

const orgTree: PickerOrgNode[] = [
  {
    id: 'group',
    name: '集团',
    children: [
      {
        id: 'company',
        name: '公司',
        children: [
          {
            id: 'division',
            name: '事业部',
            children: [
              {
                id: 'hr',
                name: '人事',
                children: [
                  { id: 'recruit', name: '招聘', children: [{ id: 'intern', name: '实习组' }] },
                  { id: 'payroll', name: '薪酬' },
                ],
              },
              { id: 'finance', name: '财务' },
            ],
          },
          { id: 'other', name: '其他公司' },
        ],
      },
    ],
  },
];

function member(id: string, orgId: string, name = id): PickerMember {
  return {
    id,
    name,
    jobNo: '',
    department: '',
    orgId,
    permissionRole: 'employee',
    status: 'normal',
  };
}

function readSource(relativePath: string): string {
  return readFileSync(fileURLToPath(new URL(relativePath, import.meta.url)), 'utf8');
}

test('keeps each member department and its ancestors, without siblings or extra children', () => {
  const filtered = pruneOrgTreeToMemberDepartments(orgTree, [
    member('a', 'recruit', '甲'),
    member('b', 'finance', '乙'),
  ]);
  assert.deepEqual(filtered, [
    {
      id: 'group',
      name: '集团',
      children: [
        {
          id: 'company',
          name: '公司',
          children: [
            {
              id: 'division',
              name: '事业部',
              children: [
                {
                  id: 'hr',
                  name: '人事',
                  children: [{ id: 'recruit', name: '招聘' }],
                },
                { id: 'finance', name: '财务' },
              ],
            },
          ],
        },
      ],
    },
  ]);
});

test('keeps one path when both members belong to the same department', () => {
  const filtered = pruneOrgTreeToMemberDepartments(orgTree, [
    member('a', 'recruit'),
    member('b', 'recruit'),
  ]);
  assert.deepEqual(filtered, [
    {
      id: 'group',
      name: '集团',
      children: [
        {
          id: 'company',
          name: '公司',
          children: [
            {
              id: 'division',
              name: '事业部',
              children: [
                {
                  id: 'hr',
                  name: '人事',
                  children: [{ id: 'recruit', name: '招聘' }],
                },
              ],
            },
          ],
        },
      ],
    },
  ]);
});

test('keeps separate roots and drops unrelated branches', () => {
  const forest: PickerOrgNode[] = [
    { id: 'a-root', name: '甲部', children: [{ id: 'a-child', name: '甲组' }] },
    { id: 'b-root', name: '乙部' },
    { id: 'c-root', name: '丙部', children: [{ id: 'c-child', name: '丙组' }] },
  ];
  assert.deepEqual(
    pruneOrgTreeToMemberDepartments(forest, [member('1', 'a-child'), member('2', 'b-root')]),
    [
      { id: 'a-root', name: '甲部', children: [{ id: 'a-child', name: '甲组' }] },
      { id: 'b-root', name: '乙部' },
    ],
  );
});

test('returns an empty tree for an empty range, a missing org id, or an unknown org id', () => {
  assert.deepEqual(pruneOrgTreeToMemberDepartments(orgTree, []), []);
  assert.deepEqual(pruneOrgTreeToMemberDepartments([], [member('a', 'recruit')]), []);
  const missingOrg = member('a', '', '招聘');
  missingOrg.department = '招聘';
  assert.deepEqual(
    pruneOrgTreeToMemberDepartments(orgTree, [missingOrg, member('b', 'recruit')]),
    [],
  );
  assert.deepEqual(pruneOrgTreeToMemberDepartments(orgTree, [member('ghost', 'missing')]), []);
});

test('custom scope limits follow the already filtered members and do not invent departments', () => {
  const scoped = [member('a', 'recruit', '甲'), member('b', 'finance', '乙')];
  const limits = customScopePickerLimits(scoped, orgTree);
  assert.deepEqual(limits.allowedMemberIds, ['a', 'b']);
  assert.deepEqual(limits.scopeOrgTree, pruneOrgTreeToMemberDepartments(orgTree, scoped));

  const empty = customScopePickerLimits([], orgTree);
  assert.deepEqual(empty.allowedMemberIds, []);
  assert.deepEqual(empty.scopeOrgTree, []);

  const missing = customScopePickerLimits([member('a', ''), member('b', 'finance', '乙')], orgTree);
  assert.deepEqual(missing.allowedMemberIds, ['a', 'b']);
  assert.deepEqual(missing.scopeOrgTree, []);
});

test('closing allow-self keeps the department tree aligned with the remaining members', () => {
  const remaining = [member('a', 'recruit', '甲')];
  const limits = customScopePickerLimits(remaining, orgTree);
  assert.deepEqual(limits.allowedMemberIds, ['a']);
  assert.equal(JSON.stringify(limits.scopeOrgTree).includes('payroll'), false);
  assert.equal(JSON.stringify(limits.scopeOrgTree).includes('recruit'), true);
});

test('only the custom scope branch prunes the org tree; other scopes and the designer dialog stay unchanged', () => {
  const builder = readSource('./member-field-utils.ts');
  const customStart = builder.indexOf("if (scope === 'custom')");
  const departmentStart = builder.indexOf("if (scope === 'by_department_field')");
  const allStart = builder.indexOf("if (scope === 'all_members'");
  assert.ok(customStart >= 0 && departmentStart > customStart && allStart > departmentStart);

  const customBody = builder.slice(customStart, departmentStart);
  const departmentBody = builder.slice(departmentStart, allStart);
  const allBody = builder.slice(allStart, builder.indexOf('return base;', allStart));
  assert.match(customBody, /customScopePickerLimits\(visibleMembers, input\.orgTree\)/);
  assert.match(customBody, /scoped \?\? scopeMembersToPickerMembers\(customMembers\)/);
  assert.doesNotMatch(departmentBody, /customScopePickerLimits|pruneOrgTreeToMemberDepartments/);
  assert.match(departmentBody, /filterOrgTreeByDepartmentRefs/);
  assert.doesNotMatch(allBody, /scopeOrgTree/);

  const designer = readSource('../modules/properties/specific/prop-member-special.vue');
  const pickerStart = designer.indexOf('async function openCustomScopePicker');
  const pickerEnd = designer.indexOf('const relatedDepartmentFieldId', pickerStart);
  const pickerBody = designer.slice(pickerStart, pickerEnd);
  assert.equal(pickerBody.includes('scopeOrgTree'), false);
  assert.equal(pickerBody.includes('buildMemberPickerOpenOptions'), false);
  assert.equal(pickerBody.includes('form-designer-member-scope'), true);

  const view = readSource('../modules/canvas/member-field-view.vue');
  assert.match(view, /filterMembersByFieldScope\(candidatePool\.value/);
  assert.match(view, /scopedCandidates: scopedCandidates\.value/);
  assert.match(view, /orgTree: orgTree\.value/);
});
