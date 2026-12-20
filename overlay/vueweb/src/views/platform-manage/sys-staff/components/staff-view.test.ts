import assert from 'node:assert/strict';
import test from 'node:test';
import type { OpsPermissionTree } from '@/service/api/ops';
import {
  STAFF_PAGE,
  filterTree,
  groupState,
  hasBlocking,
  isTotpCode,
  levelMeta,
  overrideReasonError,
  permDiff,
  scopeText,
  sodText,
  staffStatusMeta,
  toggleGroup,
} from './staff-view';

const tree: OpsPermissionTree = {
  groups: [
    {
      key: 'system',
      title: '系统设置',
      items: [
        { key: 'ops:system:staff:view', name: '查看员工', level: 1, menu: 'platform-manage_sys-staff', group: 'system', action: 'view' },
        { key: 'ops:system:role:edit', name: '修改角色', level: 3, menu: 'platform-manage_sys-staff', group: 'system', action: 'edit' },
      ],
    },
    { key: 'finance', title: '财务', items: [{ key: 'ops:finance:adjust:create', name: '发起调账', level: 3, menu: null, group: 'finance', action: 'create' }] },
  ],
  total: 3,
  actions: {},
  levels: {},
};

test('page meta matches the gateway menu key', () => {
  assert.equal(STAFF_PAGE.routeKey, 'platform-manage_sys-staff');
  assert.equal(STAFF_PAGE.localIcon, 'menu-admin-permission');
});

test('status and level labels', () => {
  assert.equal(staffStatusMeta({ status: 'active', active: true, inactive_reason: null }).label, '在职');
  assert.equal(staffStatusMeta({ status: 'left', active: false, inactive_reason: 'left' }).label, '已离职');
  assert.equal(staffStatusMeta({ status: 'active', active: false, inactive_reason: 'expired' }).label, '已过期');
  assert.equal(levelMeta(3).type, 'danger');
  assert.equal(levelMeta(1).label, 'L1');
});

test('scope text', () => {
  assert.equal(scopeText({}), '全部');
  assert.equal(scopeText({ customer: { type: 'companies', ids: [1, 2], expires_at: '2027-01-01T00:00:00+08:00' } }), '企业客户：指定 2 个客户（至 2027-01-01）');
});

test('tree filter and group toggles', () => {
  assert.deepEqual(filterTree(tree, '角色').map(g => g.key), ['system']);
  assert.equal(filterTree(tree, '').length, 2);
  assert.equal(filterTree(null, 'x').length, 0);
  const items = tree.groups[0].items;
  let picked = new Set<string>(['ops:system:staff:view']);
  assert.equal(groupState(items, picked), 'some');
  picked = toggleGroup(items, picked, true);
  assert.equal(groupState(items, picked), 'all');
  assert.equal(groupState(items, toggleGroup(items, picked, false)), 'none');
});

test('perm diff, sod and validators', () => {
  assert.deepEqual(permDiff(['a', 'b'], ['b', 'c']), { added: ['c'], removed: ['a'] });
  const c = { code: 'x', name: '财务写与运维写', level: 'block' as const, left: ['ops:finance:adjust:create'], right: ['ops:system:config:edit'] };
  assert.ok(sodText(c).startsWith('冲突'));
  assert.ok(hasBlocking([c]));
  assert.ok(!hasBlocking([{ ...c, level: 'warn' }]));
  assert.ok(overrideReasonError(' '));
  assert.equal(overrideReasonError('业务需要'), '');
  assert.ok(isTotpCode('123456'));
  assert.ok(!isTotpCode('12345a'));
});
