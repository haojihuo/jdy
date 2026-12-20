/**
 * 客户中心「运维」页签（Y2）前端单测。跑法（vueweb 目录下）：
 *   npx tsx --test src/views/platform-manage/customer-center/ops/ops.test.ts
 *
 * 覆盖：表单 → params（与 custops OpsActions::normalize 同口径）、原因校验、提示；写请求守护（只经 opsSend()，路径白名单，
 * 发起 / 复核 / 重试都带 2FA 凭证头与体），与 custops 路由 / Y1 预登记路径一致。
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
  OPS_ACTION_KEYS,
  type OpsContext,
  buildOpsParams,
  emptyOpsForm,
  opsActionHint,
  opsFields,
  opsResultText,
  validateReason,
} from './ops-model';

const HERE = dirname(fileURLToPath(import.meta.url));
const TODAY = '2026-12-09';

test('9 个动作与 custops / Y1 预登记路径一致', () => {
  assert.deepEqual(
    [...OPS_ACTION_KEYS],
    ['suspend', 'resume', 'freeze', 'unfreeze', 'extend', 'gift', 'change-edition', 'revoke-partner', 'reset-admin'],
  );
});

test('表单 → params', () => {
  const f = emptyOpsForm();
  assert.deepEqual(buildOpsParams('suspend', { ...f, reason_type: 'overdue' }, TODAY), { params: { reason_type: 'overdue' } });
  assert.deepEqual(buildOpsParams('resume', f, TODAY), { params: {} });
  assert.deepEqual(buildOpsParams('reset-admin', f, TODAY), { params: {} });
  assert.deepEqual(buildOpsParams('freeze', { ...f, scope: 'overage' }, TODAY), { params: { scope: 'overage' } });
  assert.deepEqual(buildOpsParams('extend', { ...f, days: 15 }, TODAY), { params: { days: 15 } });
  assert.ok('error' in buildOpsParams('extend', { ...f, days: 0 }, TODAY));
  assert.ok('error' in buildOpsParams('extend', { ...f, days: 367 }, TODAY));
  assert.deepEqual(buildOpsParams('gift', { ...f, kind: 'points', meter: 'ai_points', qty: 5000, valid_days: 90 }, TODAY), {
    params: { kind: 'points', meter: 'ai_points', qty: 5000, valid_days: 90 },
  });
  assert.ok('error' in buildOpsParams('gift', { ...f, kind: 'points', qty: 0 }, TODAY));
  assert.deepEqual(buildOpsParams('gift', { ...f, kind: 'pack', pack_code: 'PACK_AI_5K', valid_days: null }, TODAY), {
    params: { kind: 'pack', pack_code: 'PACK_AI_5K' },
  });
  assert.ok('error' in buildOpsParams('gift', { ...f, kind: 'pack', pack_code: '' }, TODAY));
  assert.deepEqual(buildOpsParams('gift', { ...f, kind: 'days', days: 7 }, TODAY), { params: { kind: 'days', days: 7 } });
  assert.deepEqual(buildOpsParams('change-edition', { ...f, edition_code: 'PRO', expires_at: '2027-12-31', cycle: 'YEAR' }, TODAY), {
    params: { edition_code: 'PRO', expires_at: '2027-12-31', cycle: 'YEAR' },
  });
  assert.deepEqual(buildOpsParams('change-edition', { ...f, edition_code: 'FREE' }, TODAY), { params: { edition_code: 'FREE' } });
  assert.ok('error' in buildOpsParams('change-edition', { ...f, edition_code: 'BASIC' }, TODAY), '付费版本必须填到期日');
  assert.ok('error' in buildOpsParams('change-edition', { ...f, edition_code: 'PRO', expires_at: TODAY }, TODAY), '到期日必须晚于今天');
  assert.ok('error' in buildOpsParams('change-edition', f, TODAY));
  assert.deepEqual(buildOpsParams('revoke-partner', { ...f, delegation_id: 55 }, TODAY), { params: { delegation_id: 55 } });
  assert.ok('error' in buildOpsParams('revoke-partner', f, TODAY));

  assert.deepEqual(opsFields('gift', 'pack'), ['kind', 'pack_code', 'valid_days']);
  assert.deepEqual(opsFields('reset-admin'), []);
});

test('原因 / 提示 / 结果文字', () => {
  assert.ok(validateReason('  ab '));
  assert.equal(validateReason('客户书面申请'), null);
  assert.ok(validateReason('x'.repeat(501)));
  const ctx = {
    company: { id: 12, name: 'A', company_status: 'suspended', edition_code: 'PRO', expires_at: null, sub_status: 'active' },
    billing_state: { status: 'ok', data: { auto_deduct_frozen: false, overage_suspended: false, exempt: false } },
    delegations: { status: 'ok', data: { items: [] } },
  } as unknown as Pick<OpsContext, 'company' | 'billing_state' | 'delegations'>;
  assert.equal(opsActionHint('suspend', ctx), '企业已是暂停状态');
  assert.equal(opsActionHint('resume', ctx), null);
  assert.equal(opsActionHint('unfreeze', ctx), '当前没有冻结');
  assert.equal(opsActionHint('revoke-partner', ctx), '没有进行中的服务商委托');
  assert.equal(opsResultText({ raw_status: 'failed', outcome_unknown: true }), '结果未知，可重试执行');
  assert.equal(opsResultText({ raw_status: 'succeeded', notify_status: 'sent' }), '已执行');
});

test('写请求守护：只经 opsSend()，路径白名单；发起 / 复核 / 重试带 2FA 凭证', () => {
  const src = readFileSync(join(HERE, 'ops-api.ts'), 'utf8');
  const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
  assert.equal((code.match(/axios\.request\(/g) ?? []).length, 1, 'axios.request 只在 opsSend 里');
  assert.ok(!/axios\s*\.\s*(post|put|patch|delete)\b/.test(code));
  assert.match(code, /async function opsSend<T>\(path: string, body: object, extra: Record<string, string> = \{\}\): Promise<T> \{\s*if \(!OPS_WRITE_PATHS\.some\(\(re\) => re\.test\(path\)\)\) throw/);
  assert.match(code, /method: 'post'/);
  // 白名单 = 9 个动作 + changes/{id}/approve|reject|withdraw|retry + Y1 2fa/verify
  const { OPS_WRITE_PATHS } = { OPS_WRITE_PATHS: eval(`[${/OPS_WRITE_PATHS = \[([\s\S]*?)\] as const/.exec(src)![1]}]`) as RegExp[] };
  const ok = (p: string) => OPS_WRITE_PATHS.some((re) => re.test(p));
  for (const a of OPS_ACTION_KEYS) assert.ok(ok(`/api/v1/platform/customer-center/ops-requests/${a}`), a);
  for (const s of ['approve', 'reject', 'withdraw', 'retry']) assert.ok(ok(`/api/v1/platform/customer-center/ops-requests/changes/3/${s}`), s);
  assert.ok(ok('/api/v1/ops/2fa/verify'));
  for (const bad of ['/api/v1/platform/customer-center/ops-requests/delete', '/api/v1/platform/customer-center/tags', '/api/v1/billing/admin/companies/1/grant']) {
    assert.ok(!ok(bad), bad);
  }
  // 2FA：凭证同时放头（网关 ops.perm）和体（custops）；428 清缓存重试一次
  assert.match(code, /opsSend<T>\(path, \{ \.\.\.body, verify_token: token \}, \{ 'X-Ops-Verify-Token': token \}\)/);
  assert.match(code, /if \(!isStepUpError\(e\)\) throw e;\s*clearOpsVerifyToken\(\);\s*return once\(\);/);
  assert.match(code, /\/changes\\\/\\d\+\\\/approve\$\/\.test\(url\)\) return withStepUp/);
});

test('运维页签：复用 X4 双审组件，不直接发写请求', () => {
  const vue = readFileSync(join(HERE, '..', 'components', 'tab-ops.vue'), 'utf8');
  assert.match(vue, /from '@\/components\/admin-review'/);
  assert.match(vue, /<AdminReviewPanel[^>]*:subject-id="companyId"/);
  assert.match(vue, /<SubmitReviewDialog/);
  assert.ok(!/axios/.test(vue));
});
