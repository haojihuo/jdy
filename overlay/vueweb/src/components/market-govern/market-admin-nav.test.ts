import assert from 'node:assert/strict';
import { test } from 'node:test';
import { LEGACY_KEYS, LEGACY_ROUTES, MARKET_MENUS, collectKeys, foldMarketMenus, legacyTarget, marketSearchItems, migrateFullPath, migrateTabs, visibleTabs } from './market-admin-nav';

const k = (n: string) => `platform-manage_market-${n}`;
const all = LEGACY_KEYS.map((routeKey) => ({ routeKey }));
const group = (children: { routeKey: string }[]) => [{ routeKey: 'platform-manage', children: [{ routeKey: 'platform-manage_g-partner' }, { routeKey: 'platform-manage_g-market', children }] }];
const names = (m: any[]) => m[0].children[1].children.map((c: any) => c.title ?? c.routeKey);

test('旧菜单正好 17 个，每个都有去处', () => {
  assert.equal(LEGACY_KEYS.length, 17);
  for (const key of LEGACY_KEYS) assert.ok(MARKET_MENUS.some((m) => m.key !== k('todo') && m.tabs.some((t) => t.from.includes(key))), key);
});

test('全部下发时折成六个，顺序固定', () => {
  assert.deepEqual(names(foldMarketMenus(group(all))), ['商品管理', '待我处理', '上架审核', '交易与售后', '市场运营', '市场设置']);
});

test('收到几个就显示几个，不多给', () => {
  const m = foldMarketMenus(group([{ routeKey: k('quotes') }]));
  assert.deepEqual(names(m), ['交易与售后']);
  assert.deepEqual(visibleTabs(k('trade'), collectKeys(group([{ routeKey: k('quotes') }]))).map((t) => t.name), ['quotes']);
  assert.deepEqual(names(foldMarketMenus(group([{ routeKey: k('orders') }]))), ['待我处理', '交易与售后']);
  assert.deepEqual(names(foldMarketMenus(group([{ routeKey: k('reviews') }]))), ['上架审核']);
});

test('只有新 key 时不当成有旧 key', () => {
  assert.equal(visibleTabs(k('trade'), new Set([k('trade')])).length, 0);
});

test('一个都没有：其他菜单原样', () => {
  const src = group([{ routeKey: 'platform-manage_x' }]);
  assert.deepEqual(foldMarketMenus(src), src);
});

test('平铺（没有分组）时放在第一个旧菜单的位置，其他不动', () => {
  const m = foldMarketMenus([{ routeKey: 'a' }, { routeKey: k('slots') }, { routeKey: 'b' }, { routeKey: k('orders') }, { routeKey: 'c' }]);
  assert.deepEqual(m.map((i) => i.routeKey), ['a', k('todo'), k('trade'), k('operation'), 'b', 'c']);
});

test('不改传进来的数据', () => {
  const src = group(all);
  const copy = JSON.stringify(src);
  foldMarketMenus(src);
  assert.equal(JSON.stringify(src), copy);
});

test('关掉售后：标签没有，只有售后权限的人连菜单都没有', () => {
  const only = [{ routeKey: k('after-sales') }];
  assert.deepEqual(visibleTabs(k('trade'), collectKeys(all), { showAfterSales: false }).map((t) => t.name), ['orders', 'quotes']);
  assert.deepEqual(names(foldMarketMenus(group(only), { showAfterSales: false })), ['待我处理']);
});

test('旧网址带着原参数走', () => {
  assert.equal(Object.keys(LEGACY_ROUTES).length, 15);
  assert.deepEqual(legacyTarget(k('orders'), { no: 'M1' }), { path: '/platform-manage/market-trade', query: { no: 'M1', tab: 'orders' } });
  assert.deepEqual(legacyTarget(k('after-sales'), { tab: 'refund', id: '3' }), { path: '/platform-manage/market-trade', query: { id: '3', tab: 'after-sales', sub: 'refund' } });
  assert.deepEqual(legacyTarget(k('orders'), { tab: 'dual' }), { path: '/platform-manage/market-todo', query: { tab: 'pending' } });
  assert.equal(legacyTarget(k('products'), {}), null);
  assert.equal(legacyTarget(k('reviews'), { id: '1' }), null);
});

test('存着的页签换到新位置，中文参数不坏', () => {
  assert.equal(migrateFullPath(k('orders'), '/platform-manage/market-orders?no=%E7%94%B2'), '/platform-manage/market-trade?no=%E7%94%B2&tab=orders');
  const [a, b] = migrateTabs([
    { id: '/platform-manage/market-slots', routeKey: k('slots'), routePath: '/platform-manage/market-slots', fullPath: '/platform-manage/market-slots', label: '坑位与专题' },
    { id: '/home', routeKey: 'home', routePath: '/home', fullPath: '/home', label: '首页' },
  ]);
  assert.deepEqual([a.id, a.routeKey, a.fullPath, a.label], ['/platform-manage/market-operation', k('operation'), '/platform-manage/market-operation?tab=slots', '市场运营']);
  assert.equal(b.id, '/home');
});

test('搜索：新名、原名都能搜到，没权限的搜不到', () => {
  const items = marketSearchItems(new Set(LEGACY_KEYS));
  const hit = (w: string) => items.filter((i) => i.label.includes(w)).map((i) => i.routePath);
  assert.deepEqual(hit('坑位'), ['/platform-manage/market-operation?tab=slots']);
  assert.deepEqual(hit('首页推荐位'), ['/platform-manage/market-operation?tab=slots']);
  assert.deepEqual(hit('撮合制'), ['/platform-manage/market-settings?tab=marketplace']);
  assert.deepEqual(hit('双人待办'), ['/platform-manage/market-todo?tab=pending']);
  assert.equal(new Set(items.map((i) => i.key)).size, items.length);
  assert.deepEqual(marketSearchItems(new Set([k('quotes')])).map((i) => i.routePath), ['/platform-manage/market-trade?tab=quotes']);
});
