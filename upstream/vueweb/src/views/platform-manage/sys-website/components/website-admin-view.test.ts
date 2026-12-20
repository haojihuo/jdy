import assert from 'node:assert/strict';
import test from 'node:test';
import {
  WEBSITE_ADMIN_PAGE,
  WEBSITE_ADMIN_TABS,
  builtByText,
  normalizeDomain,
  ownerText,
  parseConfigJson,
  reasonError,
  remainingText,
  siteStatusMeta,
  splitWords,
  statusActions,
} from './website-admin-view';
import { websiteAdminRoutePatches } from '../website-admin-routes';

test('page meta matches the gateway menu key', () => {
  assert.equal(WEBSITE_ADMIN_PAGE.routeKey, 'platform-manage_sys-website');
  assert.equal(websiteAdminRoutePatches.length, 1);
  assert.equal(websiteAdminRoutePatches[0].name, 'platform-manage_sys-website');
  assert.equal(websiteAdminRoutePatches[0].meta?.requiresServerMenu, true);
  assert.deepEqual(
    WEBSITE_ADMIN_TABS.map((t) => t.key),
    ['sites', 'safety', 'themes', 'sections', 'industries'],
  );
});

test('status and owner texts', () => {
  assert.equal(siteStatusMeta('online').label, '上线');
  assert.equal(siteStatusMeta('pending_review').type, 'warning');
  assert.equal(siteStatusMeta('weird').label, 'weird');
  assert.equal(builtByText('self'), '企业自建');
  assert.equal(builtByText('partner:7'), '服务商 #7 代建');
  assert.equal(ownerText('platform'), '平台');
  assert.equal(ownerText('partner:3'), '服务商 #3');
});

test('offline / restore actions', () => {
  assert.deepEqual(statusActions({ status: 'online' }), { offline: true, restore: false, blocked: '' });
  assert.deepEqual(statusActions({ status: 'offline' }), { offline: false, restore: true, blocked: '' });
  assert.equal(statusActions({ status: 'online', flags: { pending_change: true } }).blocked !== '', true);
  assert.equal(statusActions({ status: 'draft', flags: { admin_offline: true } }).restore, true);
});

test('input helpers', () => {
  assert.equal(reasonError('短'), '请写明原因（至少 4 个字）');
  assert.equal(reasonError('违规内容下线处理'), '');
  assert.deepEqual(splitWords('赌博\n博彩，赌博、 \n代开发票'), ['赌博', '博彩', '代开发票']);
  assert.equal(normalizeDomain('https://Example.com/path?q=1'), 'example.com');
  assert.equal(normalizeDomain('*.beian.gov.cn'), 'beian.gov.cn');
  assert.equal(normalizeDomain('localhost'), '');
  assert.equal(normalizeDomain('javascript:alert(1)'), '');
  const ok = parseConfigJson('{"theme":"steady-blue"}');
  assert.equal(ok.ok, true);
  assert.equal(parseConfigJson('[1]').ok, false);
  assert.equal(parseConfigJson('{bad').ok, false);
  assert.equal(remainingText(0), '已过期');
  assert.equal(remainingText(3900), '1 小时 5 分钟');
});
