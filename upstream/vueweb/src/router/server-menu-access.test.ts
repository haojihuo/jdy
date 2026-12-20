import assert from 'node:assert/strict';
import { test } from 'node:test';
import { aggregatePageRoutePatches } from '../views/aggregate-page/routes';
import { basicSettingsRoutePatches } from '../views/basic-settings/routes';
import { cubeRoutePatches } from '../views/cube/routes';
import { dashboardPageRoutePatches } from '../views/dashboard-page/routes';
import { formDesignerRoutePatches } from '../views/form-designer/routes';
import { formPrintRoutePatches } from '../views/form-print/routes';
import { messageServiceRoutePatches } from '../views/message-service/routes';
import { orgPermissionRoutePatches } from '../views/org-permission/routes';
import { platformManageRoutePatches } from '../views/platform-manage/routes';
import { userCenterRoutePatches } from '../views/user-center/routes';
import { getDefaultPlatformMenuItems } from '../constants/platform-menu';
import type { RouteMetaPatch } from './routes/patch';
import {
  type MenuGrantNode,
  type RouteAccessDecision,
  decideRouteAccess,
  hasMenuGrant,
  resolveMenuLoad,
} from './server-menu-access';

const restrictedPatches = [
  ...basicSettingsRoutePatches,
  ...orgPermissionRoutePatches,
  ...platformManageRoutePatches,
  ...cubeRoutePatches,
  ...dashboardPageRoutePatches,
  ...formDesignerRoutePatches,
  ...formPrintRoutePatches,
  ...aggregatePageRoutePatches,
  ...messageServiceRoutePatches,
  ...userCenterRoutePatches,
];

function patchMeta(name: string): RouteMetaPatch['meta'] {
  const patch = restrictedPatches.find((item) => item.name === name);
  assert.ok(patch, `缺少路由 ${name} 的权限补丁`);
  return patch.meta;
}

function grantedBy(keys: readonly string[]) {
  const menu: MenuGrantNode[] = keys.map((routeKey) => ({ routeKey }));
  return (routeKey: string) => hasMenuGrant(true, menu, routeKey);
}

function visit(
  routeName: string,
  menuKeys: readonly string[],
  overrides: Partial<Parameters<typeof decideRouteAccess>[0]> = {},
): RouteAccessDecision {
  const meta = patchMeta(routeName);
  return decideRouteAccess({
    routeName,
    isConstant: Boolean(meta.constant),
    requiresServerMenu: Boolean(meta.requiresServerMenu),
    requiresWechatService: Boolean(meta.requiresWechatService),
    activeMenu: typeof meta.activeMenu === 'string' ? meta.activeMenu : '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: 'edit',
    menuGranted: grantedBy(menuKeys),
    ...overrides,
  });
}

test('空菜单是已完成的授权结果，受限页面不放行', () => {
  const loaded = resolveMenuLoad({
    hasToken: true,
    payload: { menus: [] },
    failed: false,
  });

  assert.equal(loaded.authoritative, true);
  assert.deepEqual(loaded.menus, []);
  assert.equal(
    hasMenuGrant(loaded.authoritative, loaded.menus ?? [], 'basic-settings_qr-code'),
    false,
  );
  assert.equal(visit('basic-settings_qr-code', []).kind, 'redirect');
});

test('菜单请求失败或尚未加载时，不把全量目录当成授权', () => {
  const failed = resolveMenuLoad({
    hasToken: true,
    payload: { menus: getDefaultPlatformMenuItems() },
    failed: true,
  });
  const invalid = resolveMenuLoad({
    hasToken: true,
    payload: { menus: null },
    failed: false,
  });
  const pending = resolveMenuLoad({
    hasToken: false,
    payload: { menus: getDefaultPlatformMenuItems() },
    failed: false,
  });

  assert.equal(failed.authoritative, false);
  assert.equal(failed.menus, null);
  assert.equal(invalid.menus, null);
  assert.equal(pending.menus, null);

  const fallbackKeys = getDefaultPlatformMenuItems().flatMap((item) => [
    item.routeKey,
    ...(item.children ?? []).map((child) => child.routeKey),
  ]);
  const decision = decideRouteAccess({
    routeName: 'basic-settings_data-factory',
    isConstant: false,
    requiresServerMenu: true,
    requiresWechatService: false,
    activeMenu: '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: null,
    menuGranted: (key) =>
      hasMenuGrant(
        false,
        fallbackKeys.map((routeKey) => ({ routeKey })),
        key,
      ),
  });

  assert.deepEqual(decision, { kind: 'redirect', name: '403' });
});

test('只拥有数据工厂时可以打开设计器，不能打开二维码或审批设计器', () => {
  const keys = ['basic-settings', 'basic-settings_data-factory'];

  assert.equal(visit('basic-settings_data-factory', keys).kind, 'next');
  assert.equal(visit('data-factory-designer', keys).kind, 'next');
  assert.deepEqual(visit('basic-settings_qr-code', keys), { kind: 'redirect', name: '403' });
  assert.deepEqual(visit('basic-settings_approval-flow-designer', keys), {
    kind: 'redirect',
    name: '403',
  });
  assert.equal(
    hasMenuGrant(
      true,
      [{ routeKey: 'basic-settings', children: [{ routeKey: 'basic-settings_data-factory' }] }],
      'basic-settings_qr-code',
    ),
    false,
  );
});

test('系统设置权限打开设计器，不打开应用运行页；应用菜单相反', () => {
  const settings = ['basic-settings_cube-system'];
  const cube = ['cube'];

  assert.equal(visit('basic-settings_cube-system', settings).kind, 'next');
  assert.equal(visit('form-designer', settings).kind, 'next');
  assert.equal(visit('form-print_editor', settings).kind, 'next');
  assert.equal(visit('aggregate-page_editor', settings).kind, 'next');
  assert.equal(visit('dashboard-page_editor', settings).kind, 'next');
  assert.equal(visit('dashboard-page_runtime', settings).kind, 'redirect');
  assert.equal(visit('aggregate-page_runtime', settings).kind, 'redirect');
  assert.equal(visit('cube_system-manage', settings).kind, 'redirect');

  assert.equal(visit('cube_system-manage', cube).kind, 'next');
  assert.equal(visit('dashboard-page_runtime', cube).kind, 'next');
  assert.equal(visit('aggregate-page_runtime', cube).kind, 'next');
  assert.equal(visit('dashboard-page_editor', cube).kind, 'redirect');
  assert.equal(visit('form-designer', cube).kind, 'redirect');
});

test('组织权限和平台页面只认自己的叶子，合同页不认平台父菜单', () => {
  assert.equal(visit('org-permission_internal-org', ['org-permission']).kind, 'redirect');
  assert.equal(visit('org-permission_internal-org', ['org-permission_internal-org']).kind, 'next');
  assert.equal(
    visit('org-permission_system-manage', ['org-permission_internal-org']).kind,
    'redirect',
  );
  assert.equal(visit('platform-manage_contract-list', ['platform-manage']).kind, 'redirect');
  assert.equal(
    visit('platform-manage_contract-list', ['platform-manage_customer-manage']).kind,
    'next',
  );
  assert.equal(visit('message-service_push-setting', ['basic-settings_message-push']).kind, 'next');
  assert.equal(visit('message-service_push-manage', ['basic-settings_qr-code']).kind, 'redirect');
});

test('无授权时直接访问基础设置和云平台页面进入 403', () => {
  const blocked = [
    'basic-settings_cube-system',
    'basic-settings_approval-flow',
    'basic-settings_data-factory',
    'basic-settings_message-push',
    'basic-settings_qr-code',
    'data-factory-designer',
    'basic-settings_approval-flow-designer',
    'org-permission_internal-org',
    'org-permission_system-manage',
    'org-permission_admin-permission',
    'platform-manage_package-config',
    'platform-manage_customer-manage',
  ];

  blocked.forEach((routeName) => {
    assert.equal(visit(routeName, []).kind, 'redirect', routeName);
  });
});

test('登录、403、个人中心、改密、分享和消息中心不因缺少菜单被拦截', () => {
  const loggedOut = {
    isLogin: false,
    menuGranted: () => false,
    wechatResolved: true,
    wechatAccess: null,
    mustChangePassword: false,
    requiresServerMenu: false,
    requiresWechatService: false,
    activeMenu: '',
  } as const;

  assert.deepEqual(decideRouteAccess({ ...loggedOut, routeName: '403', isConstant: true }), {
    kind: 'next',
  });
  assert.deepEqual(decideRouteAccess({ ...loggedOut, routeName: 'share-form', isConstant: true }), {
    kind: 'next',
  });
  assert.deepEqual(
    decideRouteAccess({ ...loggedOut, routeName: 'login-wechat-callback', isConstant: true }),
    { kind: 'next' },
  );
  assert.deepEqual(
    decideRouteAccess({ ...loggedOut, routeName: 'basic-settings_qr-code', isConstant: false }),
    { kind: 'redirect', name: 'login' },
  );

  assert.equal(
    decideRouteAccess({
      routeName: 'home',
      isConstant: false,
      requiresServerMenu: false,
      requiresWechatService: false,
      activeMenu: '',
      isLogin: true,
      mustChangePassword: false,
      wechatResolved: true,
      wechatAccess: null,
      menuGranted: () => false,
    }).kind,
    'next',
  );
  assert.equal(
    decideRouteAccess({
      routeName: 'user-center_personal-center',
      isConstant: false,
      requiresServerMenu: Boolean(patchMeta('user-center_personal-center').requiresServerMenu),
      requiresWechatService: false,
      activeMenu: '',
      isLogin: true,
      mustChangePassword: false,
      wechatResolved: true,
      wechatAccess: null,
      menuGranted: () => false,
    }).kind,
    'next',
  );
  assert.equal(
    decideRouteAccess({
      routeName: 'message-service_message-center',
      isConstant: false,
      requiresServerMenu: false,
      requiresWechatService: false,
      activeMenu: '',
      isLogin: true,
      mustChangePassword: false,
      wechatResolved: true,
      wechatAccess: null,
      menuGranted: () => false,
    }).kind,
    'next',
  );
});

test('强制改密优先于业务页面，微信服务仍必须是 edit', () => {
  const forced = visit('basic-settings_cube-system', ['basic-settings_cube-system'], {
    mustChangePassword: true,
  });
  assert.deepEqual(forced, {
    kind: 'redirect',
    name: 'user-center_change-password',
    query: { forced: '1' },
  });

  const passwordPage = decideRouteAccess({
    routeName: 'user-center_change-password',
    isConstant: false,
    requiresServerMenu: false,
    requiresWechatService: false,
    activeMenu: '',
    isLogin: true,
    mustChangePassword: true,
    wechatResolved: false,
    wechatAccess: null,
    menuGranted: () => false,
  });
  assert.equal(passwordPage.kind, 'next');

  const wechatMeta = patchMeta('user-center_wechat-service');
  const pending = decideRouteAccess({
    routeName: 'user-center_wechat-service',
    isConstant: false,
    requiresServerMenu: Boolean(wechatMeta.requiresServerMenu),
    requiresWechatService: Boolean(wechatMeta.requiresWechatService),
    activeMenu: '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: false,
    wechatAccess: null,
    menuGranted: () => true,
  });
  assert.equal(pending.kind, 'need-wechat');

  const denied = decideRouteAccess({
    routeName: 'user-center_wechat-service',
    isConstant: false,
    requiresServerMenu: false,
    requiresWechatService: true,
    activeMenu: '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: 'none',
    menuGranted: () => true,
  });
  assert.deepEqual(denied, { kind: 'redirect', name: '403' });

  const allowed = decideRouteAccess({
    routeName: 'user-center_wechat-service',
    isConstant: false,
    requiresServerMenu: false,
    requiresWechatService: true,
    activeMenu: '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: 'edit',
    menuGranted: () => false,
  });
  assert.equal(allowed.kind, 'next');
});

test('换企业后的空授权替换旧菜单，旧路由键不再放行', () => {
  const previous = [{ routeKey: 'org-permission_system-manage' }];
  assert.equal(hasMenuGrant(true, previous, 'org-permission_system-manage'), true);

  const next = resolveMenuLoad({
    hasToken: true,
    payload: { menus: [{ routeKey: 'home' }] },
    failed: false,
  });

  assert.equal(next.authoritative, true);
  assert.equal(
    hasMenuGrant(next.authoritative, next.menus ?? [], 'org-permission_system-manage'),
    false,
  );
  assert.equal(visit('org-permission_system-manage', ['home']).kind, 'redirect');
});
