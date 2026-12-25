/**
 * 合作伙伴中心左侧栏的单测。跑法（vueweb 目录下）：npx tsx --test src/components/partner/partner-center-menu.test.ts
 * 各身份的子项照 partner-service MenuContext::centerItems、market-service MenuContext::PARTNER 和网关 InjectSiteMarketMenu 的规则写。
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  PARTNER_BACK_KEY,
  PARTNER_GROUPS,
  PARTNER_HOME,
  PARTNER_JOIN,
  PARTNER_LOADING_KEY,
  PARTNER_PROGRESS_KEY,
  PARTNER_RETRY_KEY,
  type PartnerMenuNode,
  arrangePartnerMenus,
  isPartnerArea,
  isReturnableRoute,
  mainSiderMenus,
  menuFailedRedirect,
  partnerOpenKeys,
  partnerSearchAlias,
  partnerSelectedKey,
  partnerSiderMenus,
  partnerStage,
  resolvePartnerMenuTarget,
  withPartnerCenterTitles,
} from './partner-center-menu';

const CORE = ['overview', 'profile', 'memberships', 'customers', 'pool', 'delegations', 'score', 'promo', 'earnings', 'team'];
const MARKET = ['market-works', 'market-products', 'market-pricing', 'market-sales', 'market-quotes', 'market-promotion', 'market-apply'];
const SITE = ['distribution', 'site-projects', 'site-kit'];

/** 身份 → 网关下发的子项（短 key） */
const IDENTITIES: Record<string, string[]> = {
  申请中或入驻中: ['overview', 'profile', 'team', ...MARKET, ...SITE],
  全功能超管: [...CORE, ...MARKET, ...SITE],
  只做推广: ['overview', 'profile', 'memberships', 'score', 'promo', 'earnings', 'team'],
  卖应用: ['overview', 'profile', 'memberships', 'score', 'promo', 'earnings', 'team', ...MARKET],
  服务商: ['overview', 'profile', 'memberships', 'customers', 'pool', 'delegations', 'score', 'promo', 'earnings', 'team', ...SITE],
  合作管理员工: ['overview', 'score', 'customers', 'pool', 'promo'],
  委托成员: ['overview', 'score', 'delegations', 'promo'],
  财务员工: ['overview', 'score', 'promo', 'earnings'],
  已暂停: ['overview', 'profile', 'memberships', 'score', 'earnings', 'team', ...MARKET],
  平台冻结: ['overview', 'profile', 'memberships', 'score', 'promo', 'earnings', 'team', ...MARKET],
  退出中: ['overview', 'profile', 'memberships', 'score', 'earnings', 'team', ...MARKET],
};

const make = (i: { key: string; label: string }) => ({ key: i.key, label: i.label }) as PartnerMenuNode;

function backend(items: string[] | null): PartnerMenuNode[] {
  const menus: PartnerMenuNode[] = [
    { key: 'home', label: '工作台' },
    { key: 'cube', label: 'CUBE', children: [{ key: 'cube_system-manage--1', label: '甲' }] },
  ];
  if (items) {
    menus.push({ key: 'partner-center', label: '合作伙伴中心', children: items.map((k) => ({ key: `partner-center_${k}`, label: `旧:${k}` })) });
  }
  return menus;
}

const leaves = (nodes: PartnerMenuNode[]): string[] => nodes.flatMap((n) => (n.children?.length ? leaves(n.children) : [n.key]));

test('分类不超过 6 个，每类不超过 6 项，20 个旧菜单都有去处且不重复', () => {
  assert.ok(PARTNER_GROUPS.length <= 6);
  PARTNER_GROUPS.forEach((g) => assert.ok(g.items.length >= 1 && g.items.length <= 6, g.title));
  const all = [PARTNER_HOME, ...PARTNER_GROUPS.flatMap((g) => g.items.map((i) => i.key))];
  assert.equal(new Set(all).size, all.length);
  assert.deepEqual([...all].sort(), [...CORE, ...MARKET, ...SITE].map((k) => `partner-center_${k}`).sort());
});

for (const [name, items] of Object.entries(IDENTITIES)) {
  test(`${name}：左侧栏项目与网关下发一致，不多不少`, () => {
    const arranged = arrangePartnerMenus(backend(items), make);
    const sider = partnerSiderMenus(arranged, make);
    assert.equal(sider[0].key, PARTNER_BACK_KEY);
    if (items.includes('score')) {
      assert.equal(partnerStage(arranged), 'established');
      assert.deepEqual(leaves(sider).slice(1).sort(), items.map((k) => `partner-center_${k}`).sort());
      assert.equal(sider[1].key, PARTNER_HOME);
      sider.forEach((n) => assert.ok(!n.children || n.children.length > 0, '没有空分类'));
      leaves(sider).slice(1).forEach((k) => {
        const node = arranged[2].children!.find((c) => c.key === k)!;
        assert.ok(!node.label.startsWith('旧:'), `${k} 已改名`);
      });
    } else {
      assert.equal(partnerStage(arranged), 'onboarding');
      assert.deepEqual(leaves(sider), [PARTNER_BACK_KEY, PARTNER_JOIN, PARTNER_PROGRESS_KEY]);
    }
  });
}

test('未入驻 / 普通员工：没有合作伙伴中心，工作台菜单原样；申请页只有返回、申请、进度', () => {
  const menus = backend(null);
  assert.deepEqual(arrangePartnerMenus(menus, make), menus);
  assert.deepEqual(mainSiderMenus(menus), menus);
  assert.equal(partnerStage(menus), 'none');
  assert.deepEqual(leaves(partnerSiderMenus(menus, make)), [PARTNER_BACK_KEY, PARTNER_JOIN, PARTNER_PROGRESS_KEY]);
});

test('工作台左侧栏：合作伙伴中心收成一个入口，其他菜单不变', () => {
  const src = backend(IDENTITIES.全功能超管);
  const main = mainSiderMenus(arrangePartnerMenus(src, make));
  assert.deepEqual(main.slice(0, 2), src.slice(0, 2));
  assert.deepEqual(main[2], { key: 'partner-center', label: '合作伙伴中心' });
});

test('没归类的新页面不会消失', () => {
  const sider = partnerSiderMenus(arrangePartnerMenus(backend(['overview', 'score', 'brand-new']), make), make);
  assert.equal(sider.at(-1)!.key, 'partner-center_brand-new');
});

test('整理不改原来的数组', () => {
  const src = backend(IDENTITIES.全功能超管);
  const copy = structuredClone(src);
  mainSiderMenus(arrangePartnerMenus(src, make));
  assert.deepEqual(src, copy);
});

test('区域判断', () => {
  for (const n of ['partner-join', 'partner-center_overview', 'partner-center_wallets', 'partner-center_market-work-editor']) assert.ok(isPartnerArea(n), n);
  for (const n of ['home', 'service-provider_directory', 'platform-manage_partner-list', 'delegate-enter', undefined, null]) assert.ok(!isPartnerArea(n), String(n));
});

test('高亮：申请页、进度页、入驻中的概览、已入驻办手续', () => {
  const r = (name: string, query: Record<string, unknown> = {}) => ({ name, query });
  assert.equal(partnerSelectedKey(r('partner-join'), 'none'), PARTNER_JOIN);
  assert.equal(partnerSelectedKey(r('partner-join', { tab: 'mine' }), 'none'), PARTNER_PROGRESS_KEY);
  assert.equal(partnerSelectedKey(r('partner-join', { no: 'PA1' }), 'onboarding'), PARTNER_PROGRESS_KEY);
  assert.equal(partnerSelectedKey(r('partner-join', { instance: 'PA1' }), 'onboarding'), PARTNER_PROGRESS_KEY);
  assert.equal(partnerSelectedKey(r('partner-center_overview'), 'onboarding'), PARTNER_PROGRESS_KEY);
  assert.equal(partnerSelectedKey(r('partner-join', { purpose: 'exit' }), 'established'), 'partner-center_memberships');
  assert.equal(partnerSelectedKey(r('partner-center_earnings'), 'established'), null);
  assert.equal(partnerSelectedKey(r('home'), 'established'), null);
});

test('点击专用项的去向', () => {
  assert.deepEqual(resolvePartnerMenuTarget(PARTNER_BACK_KEY, 'established'), { name: 'home' });
  assert.deepEqual(resolvePartnerMenuTarget('partner-center', 'established'), { name: PARTNER_HOME });
  assert.deepEqual(resolvePartnerMenuTarget('partner-center', 'onboarding'), { name: PARTNER_JOIN, query: { tab: 'mine' } });
  assert.equal(resolvePartnerMenuTarget('partner-center_earnings', 'established'), null);
  assert.equal(resolvePartnerMenuTarget('cube', 'none'), null);
});

test('展开规则：项目少全部展开，多了只展开当前分类', () => {
  const few = partnerSiderMenus(arrangePartnerMenus(backend(IDENTITIES.只做推广), make), make);
  assert.equal(partnerOpenKeys(few, PARTNER_HOME).length, few.filter((x) => x.children).length);
  const many = partnerSiderMenus(arrangePartnerMenus(backend(IDENTITIES.全功能超管), make), make);
  assert.deepEqual(partnerOpenKeys(many, 'partner-center_earnings'), ['partner-center--g-income']);
  assert.deepEqual(partnerOpenKeys(many, PARTNER_HOME), []);
});

test('旧名字能搜到；页签标题跟着改，其余 meta 不动', () => {
  assert.ok(partnerSearchAlias('partner-center_pool').includes('公海池'));
  assert.equal(partnerSearchAlias('home'), '');
  const out = withPartnerCenterTitles([
    { name: 'partner-center_earnings', meta: { title: '推广收益', requiresServerMenu: true } },
    { name: 'home', meta: { title: '工作台' } },
  ]);
  assert.deepEqual(out, [
    { name: 'partner-center_earnings', meta: { title: '推广佣金与提现', requiresServerMenu: true } },
    { name: 'home', meta: { title: '工作台' } },
  ]);
});

test('已是伙伴又在申请另一种身份：完整菜单 + 查看进度', () => {
  const arranged = arrangePartnerMenus(backend(IDENTITIES.全功能超管), make);
  const sider = partnerSiderMenus(arranged, make, { load: 'ready', pending: true });
  assert.deepEqual(sider.slice(0, 3).map((n) => n.key), [PARTNER_BACK_KEY, PARTNER_HOME, PARTNER_PROGRESS_KEY]);
  assert.equal(leaves(sider).length, 22);
  assert.equal(partnerSelectedKey({ name: 'partner-join', query: { no: 'PA2' } }, 'established', true), PARTNER_PROGRESS_KEY);
  assert.equal(partnerSelectedKey({ name: 'partner-join', query: { no: 'PA2' } }, 'established', false), 'partner-center_memberships');
  assert.equal(partnerSelectedKey({ name: 'partner-join', query: { purpose: 'renew' } }, 'established', true), 'partner-center_memberships');
});

for (const name of ['已暂停', '平台冻结', '退出中']) {
  test(`${name}：收入、货款与订单、评分申诉、身份都还在`, () => {
    const keys = leaves(partnerSiderMenus(arrangePartnerMenus(backend(IDENTITIES[name]), make), make, { load: 'ready' }));
    for (const k of ['earnings', 'market-sales', 'score', 'memberships', 'market-products']) assert.ok(keys.includes(`partner-center_${k}`), k);
  });
}

test('菜单加载中 / 失败：不显示「申请入驻」，失败给重试', () => {
  assert.deepEqual(leaves(partnerSiderMenus([], make, { load: 'loading' })), [PARTNER_BACK_KEY, PARTNER_LOADING_KEY]);
  assert.deepEqual(leaves(partnerSiderMenus([], make, { load: 'failed' })), [PARTNER_BACK_KEY, PARTNER_RETRY_KEY]);
  assert.deepEqual(leaves(partnerSiderMenus([], make, { load: 'ready' })), [PARTNER_BACK_KEY, PARTNER_JOIN, PARTNER_PROGRESS_KEY]);
});

test('返回工作台只记工作台页面，伙伴区域、登录、异常页都不记', () => {
  for (const n of ['home', 'app-market_home', 'platform-manage_partner-list']) assert.ok(isReturnableRoute({ name: n, meta: {} }), n);
  for (const n of ['partner-center_overview', 'partner-join', 'login', '403', 'root', 'delegate-enter', undefined]) assert.ok(!isReturnableRoute({ name: n, meta: {} }), String(n));
  assert.ok(!isReturnableRoute({ name: 'share', meta: { constant: true } }));
});

test('菜单没取到时说「没加载出来」，真没权限时照旧', () => {
  const no = { kind: 'redirect', name: '403' };
  const to = { name: 'partner-center_earnings', fullPath: '/partner-center/earnings?a=1' };
  assert.deepEqual(menuFailedRedirect(no, 'failed', to), { name: '403', query: { reason: 'menu-failed', from: to.fullPath } });
  assert.equal(menuFailedRedirect(no, 'ready', to), null);
  assert.equal(menuFailedRedirect({ kind: 'redirect', name: 'home' }, 'failed', to), null);
  assert.equal(menuFailedRedirect({ kind: 'allow' }, 'failed', to), null);
  assert.equal(menuFailedRedirect(no, 'failed', { name: 'app-market_home', fullPath: '/app-market/home' }), null);
});

test('入驻中打开资料、团队：左侧栏选中「查看进度」；已入驻不受影响', () => {
  for (const n of ['partner-center_overview', 'partner-center_profile', 'partner-center_team']) {
    assert.equal(partnerSelectedKey({ name: n, query: {} }, 'onboarding'), PARTNER_PROGRESS_KEY);
    assert.equal(partnerSelectedKey({ name: n, query: {} }, 'established'), null);
  }
});
