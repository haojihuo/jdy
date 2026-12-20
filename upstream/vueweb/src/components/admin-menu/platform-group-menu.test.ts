/**
 * 平台后台 M1：三级平台菜单（平台管理 → 分组 → 页面）的前端单测。
 * 跑法（vueweb 目录下）：npx tsx --test src/components/admin-menu/platform-group-menu.test.ts
 *
 * 覆盖：分组概览页只列后端下发的子项；三级菜单下的准入（页面 key 递归收集、分组 key 不放开组内页面、
 * contract-list 仍按 activeMenu 认 customer-manage）；分组路由 meta 齐全。
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  type MenuGrantNode,
  decideRouteAccess,
  hasMenuGrant,
} from '../../router/server-menu-access';
import {
  PLATFORM_GROUPS,
  PLATFORM_PAGE_DESCRIPTIONS,
  findMenuNode,
  isPlatformGroupKey,
  platformGroupEntries,
} from './platform-group-menu';
import { platformGroupRoutePatches } from './platform-group-routes';

/** 网关 Jdy2PlatformMenuGrouper 下发的形状（节选） */
const MENUS: MenuGrantNode[] = [
  { routeKey: 'home' },
  {
    routeKey: 'platform-manage',
    children: [
      {
        routeKey: 'platform-manage_g-customer',
        children: [
          { routeKey: 'platform-manage_customer-manage' },
          { routeKey: 'platform-manage_enterprise-audit' },
        ],
      },
      {
        routeKey: 'platform-manage_g-partner',
        children: [
          { routeKey: 'platform-manage_partner-reviews' },
          { routeKey: 'platform-manage_partner-list' },
          { routeKey: 'platform-manage_partner-reports' },
        ],
      },
      {
        routeKey: 'platform-manage_g-other',
        children: [{ routeKey: 'platform-manage_brand-new' }],
      },
    ],
  },
  { routeKey: 'user-center', children: [{ routeKey: 'user-center_profile' }] },
];

function visit(routeName: string, menus: MenuGrantNode[], activeMenu = '') {
  return decideRouteAccess({
    routeName,
    isConstant: false,
    requiresServerMenu: true,
    requiresWechatService: false,
    activeMenu,
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: 'edit',
    menuGranted: (key) => hasMenuGrant(true, menus, key),
  }).kind;
}

test('分组概览页只列后端下发给当前用户的子项，顺序同菜单', () => {
  assert.deepEqual(
    platformGroupEntries(MENUS, 'platform-manage_g-partner').map((n) => n.routeKey),
    ['platform-manage_partner-reviews', 'platform-manage_partner-list', 'platform-manage_partner-reports'],
  );
  assert.deepEqual(platformGroupEntries(MENUS, 'platform-manage_g-market'), [], '没下发的组没有卡片');
  assert.deepEqual(
    platformGroupEntries(MENUS, 'platform-manage_g-other').map((n) => n.routeKey),
    ['platform-manage_brand-new'],
  );
  // 前端 App.Global.Menu 用 key（routeKey 也在）：两种形状都认
  const globalMenus = [
    { key: 'platform-manage', children: [{ key: 'platform-manage_g-ai', children: [{ key: 'platform-manage_ai-models' }] }] },
  ];
  assert.deepEqual(platformGroupEntries(globalMenus, 'platform-manage_g-ai').map((n) => n.key), ['platform-manage_ai-models']);
  // 嵌套分组（不该出现）也展开，页面不丢
  const nested = [
    {
      routeKey: 'platform-manage',
      children: [
        {
          routeKey: 'platform-manage_g-market',
          children: [{ routeKey: 'platform-manage_g-x', children: [{ routeKey: 'platform-manage_market-orders' }] }],
        },
      ],
    },
  ];
  assert.deepEqual(platformGroupEntries(nested, 'platform-manage_g-market').map((n) => n.routeKey), [
    'platform-manage_market-orders',
  ]);
  assert.equal(findMenuNode(MENUS, 'platform-manage_partner-list')?.routeKey, 'platform-manage_partner-list');
  assert.equal(findMenuNode(MENUS, 'nope'), null);
});

test('三级菜单下的准入：页面 key 递归收集，分组 key 不放开组内其它页面', () => {
  assert.equal(visit('platform-manage_partner-list', MENUS), 'next', '第三级页面照常放行');
  assert.equal(visit('platform-manage_g-partner', MENUS), 'next', '分组概览页：下发了分组就能进');
  assert.equal(visit('platform-manage_g-market', MENUS), 'redirect', '没下发的分组概览页进不来');
  assert.equal(visit('platform-manage_partner-tiers', MENUS), 'redirect', '同组没下发的页面不因分组 key 放开');
  assert.equal(
    visit('platform-manage_contract-list', MENUS, 'platform-manage_customer-manage'),
    'next',
    '合同页仍按 activeMenu 认 customer-manage（它现在在第三级）',
  );
  assert.equal(visit('platform-manage_contract-list', [{ routeKey: 'platform-manage_g-customer' }], 'platform-manage_customer-manage'), 'redirect');
});

test('分组路由 meta：每个分组一个真实路由，都要 requiresServerMenu 与中文标题', () => {
  const keys = PLATFORM_GROUPS.map((g) => g.key);
  assert.equal(keys.length, 11, '10 个分组 + 其他');
  assert.equal(new Set(keys).size, keys.length);
  assert.ok(keys.every((k) => isPlatformGroupKey(k)));
  assert.deepEqual(
    platformGroupRoutePatches.map((p) => p.name),
    keys,
  );
  for (const p of platformGroupRoutePatches) {
    assert.equal(p.meta.requiresServerMenu, true, p.name);
    assert.equal(p.meta.i18nKey, null, p.name);
    assert.ok(typeof p.meta.title === 'string' && p.meta.title.length > 0, p.name);
    assert.ok(typeof p.meta.localIcon === 'string' && p.meta.localIcon.length > 0, p.name);
  }
  // 说明表里不能混进分组 key
  assert.ok(Object.keys(PLATFORM_PAGE_DESCRIPTIONS).every((k) => !isPlatformGroupKey(k)));
});
