/**
 * 日志中心前端纯函数测试（平台后台 X2）。跑法（vueweb 目录）：npx tsx --test src/views/platform-manage/log-center/components/log-center.test.ts
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { logCenterRoutePatches } from '../log-routes';
import {
  ACTION_LABEL,
  MY_LOGIN_ROUTE,
  PLATFORM_COLUMNS,
  PLATFORM_FILTERS,
  PLATFORM_LOG_PAGES,
  TENANT_COLUMNS,
  TENANT_FILTERS,
  TENANT_LOG_PAGES,
  actionText,
  fmtAt,
  label,
  LOGIN_METHOD_LABEL,
  shortJson,
  targetText,
  toTimeline,
} from './log-center-dict';

const here = dirname(fileURLToPath(import.meta.url));

test('平台 10 页与网关菜单、分组表同序', () => {
  assert.deepEqual(
    PLATFORM_LOG_PAGES.map((p) => p.routeKey),
    [
      'platform-manage_log-timeline',
      'platform-manage_log-login',
      'platform-manage_log-audit',
      'platform-manage_log-events',
      'platform-manage_log-ai',
      'platform-manage_log-billing',
      'platform-manage_log-security',
      'platform-manage_log-system',
      'platform-manage_log-tail',
      'platform-manage_log-access',
    ],
  );
  // 每页都有目录（elegant 按目录生成路由）
  for (const p of PLATFORM_LOG_PAGES) {
    const dir = p.routeKey.replace('platform-manage_', '');
    assert.ok(readFileSync(join(here, '..', '..', dir, 'index.vue'), 'utf8').includes('defineOptions'), dir);
  }
  for (const p of TENANT_LOG_PAGES) {
    const dir = p.routeKey.replace('org-security_', '');
    assert.ok(readFileSync(join(here, '..', '..', '..', 'org-security', dir, 'index.vue'), 'utf8').includes('defineOptions'), dir);
  }
});

test('路由 meta：菜单页都要求服务端菜单，我的登录记录不进侧栏', () => {
  const byName = new Map(logCenterRoutePatches.map((p) => [p.name, p.meta]));
  assert.equal(byName.size, 10 + 1 + 4 + 1);
  for (const p of [...PLATFORM_LOG_PAGES, ...TENANT_LOG_PAGES]) {
    assert.equal(byName.get(p.routeKey)?.requiresServerMenu, true, p.routeKey);
    assert.equal(byName.get(p.routeKey)?.i18nKey, null);
  }
  assert.equal(byName.get(MY_LOGIN_ROUTE)?.hideInMenu, true);
  assert.equal(byName.get(MY_LOGIN_ROUTE)?.requiresServerMenu, undefined);
  assert.equal(byName.get('org-security')?.title, '安全');
});

test('列与筛选：每类都有；企业端不出现企业 / 侧 / 来源这类强制项', () => {
  for (const k of ['login', 'audit', 'events', 'ai', 'security', 'access']) {
    assert.ok(PLATFORM_COLUMNS[k]?.length, k);
    assert.ok(PLATFORM_FILTERS[k]?.length, k);
  }
  for (const k of ['login', 'my-login', 'audit', 'platform-ops']) {
    assert.ok(TENANT_COLUMNS[k]?.length, k);
    const keys = TENANT_FILTERS[k].map((f) => f.key);
    for (const forbidden of ['company_id', 'side', 'source', 'level']) assert.ok(!keys.includes(forbidden), `${k}:${forbidden}`);
  }
  assert.ok(TENANT_FILTERS.login.find((f) => f.key === 'user_id')?.adminOnly);
  const opsCols = TENANT_COLUMNS['platform-ops'].map((c) => c.key);
  assert.ok(!opsCols.includes('ip') && !opsCols.includes('actor_user_id') && opsCols.includes('actor_display'));
});

test('时间线按时间倒序合并三类', () => {
  const tl = toTimeline(
    [{ id: 1, at: '2026-12-08T10:00:00.000+08:00', result: 'fail', method: 'password', event: 'login', ip: '1.1.1.1' }],
    [{ id: 2, at: '2026-12-08T11:00:00.000+08:00', side: 'platform', action: 'customer.view_detail', actor_name: '张三', result: 'success' }],
    [{ id: 3, at: '2026-12-08T09:00:00.000+08:00', type: 'market.install', summary: '安装 X' }],
  );
  assert.deepEqual(
    tl.map((t) => t.key),
    ['a-2', 'l-1', 'e-3'],
  );
  assert.equal(tl[1].tag, 'danger');
  assert.match(tl[1].title, /登录失败（密码）/);
  assert.equal(tl[0].tag, 'warning');
});

test('格式化', () => {
  assert.equal(fmtAt('2026-12-08T10:00:01.123+08:00'), '2026-12-08 10:00:01');
  assert.equal(fmtAt(null), '—');
  assert.equal(label(LOGIN_METHOD_LABEL, 'sms'), '短信');
  assert.equal(label(LOGIN_METHOD_LABEL, 'zzz'), 'zzz');
  assert.equal(shortJson({ a: 'x'.repeat(200) }, 10), '{"a":"xxxx…');
  assert.equal(targetText({ target_type: 'company', target_id: 12, target_name: '甲' }), 'company #12 甲');
  assert.equal(targetText({}), '—');
});

test('企业端动作中文名：Y2 九个客户运维动作、Y3 代查看（FD5）', () => {
  for (const a of ['suspend', 'resume', 'freeze', 'unfreeze', 'extend', 'gift', 'change-edition', 'revoke-partner', 'reset-admin']) {
    assert.ok(ACTION_LABEL[`customer_ops.${a}`], `customer_ops.${a} 缺中文名`);
  }
  for (const a of ['grant_create', 'grant_revoke', 'request_submit', 'request_approve', 'request_reject', 'request_withdraw', 'session_enter', 'session_reenter', 'token_exchange', 'session_end', 'view', 'denied', 'exit']) {
    assert.ok(ACTION_LABEL[`support.${a}`], `support.${a} 缺中文名`);
  }
  assert.equal(actionText('customer_ops.extend'), '延期订阅');
  assert.equal(actionText('form.create'), 'form.create');
  assert.equal(actionText(null), '—');
  assert.equal(TENANT_COLUMNS['platform-ops'].find((c) => c.key === 'action')?.render, 'action');
  assert.equal(TENANT_COLUMNS.audit.find((c) => c.key === 'action')?.render, 'action');
});

test('客户中心「日志」页签优先跳时间线', () => {
  const src = readFileSync(join(here, '..', '..', 'customer-center', 'components', 'tab-logs.vue'), 'utf8');
  assert.match(src, /LOG_CENTER_ROUTES = \['platform-manage_log-timeline'/);
});
