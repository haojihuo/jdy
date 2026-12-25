import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MAX_EVIDENCE, canUrgent, countText, decisionToast, diffLines, draftProblem, errorLines, evidenceProblem, leftText, levelAllowed, mayStrand, splitStranded, strandedInfo, todoTotal, permText } from './govern-dict';

test('提交前检查', () => {
  const d = (o: object) => draftProblem({ action: 'PRODUCT_OFF_SHELF', reason_code: 'QUALITY', reason: '投诉多', level: 'GENERAL', ...o });
  assert.equal(d({}), '');
  assert.equal(d({ reason_code: '' }), '先选原因分类');
  assert.equal(d({ reason: '   ' }), '先写原因');
  assert.match(d({ reason_code: 'OTHER', reason: '九个字九个字九个字' }), /10 个字/);
  assert.equal(d({ reason_code: 'OTHER', reason: '一二三四五六七八九十' }), '');
  assert.match(d({ level: '' }), /算不算违规/);
  assert.match(d({ action: 'PRODUCT_FORCE_DELETE', level: undefined }), /算不算违规/);
  assert.equal(d({ action: 'PRODUCT_PAUSE', level: '' }), '');
  assert.match(d({ reason_code: 'PARTNER_ASK', level: 'SEVERE' }), /不能算违规/);
  assert.equal(d({ reason_code: 'PARTNER_ASK', level: 'NONE' }), '');
  assert.match(d({ action: 'PRODUCT_RECALL' }), /版本/);
});

test('资料不对：逐条列出，不重复', () => {
  assert.deepEqual(errorLines({ category: ['请选择类目'], price: ['价格不对', '请选择类目'], x: 3 }), ['请选择类目', '价格不对']);
  assert.deepEqual([errorLines(null), errorLines('坏了')], [[], []]);
});

test('付了钱还没装的客户', () => {
  assert.deepEqual(strandedInfo({ companies: 2, lines: 3, pay_cents: 19900, need_plan: true }), { companies: 2, payCents: 19900, needPlan: true });
  assert.deepEqual([strandedInfo(undefined), strandedInfo(null), strandedInfo({ companies: 0, need_plan: false })], [null, null, null]);
  const s = { companies: 2, payCents: 1, needPlan: true };
  assert.deepEqual(splitStranded(['马上下架', '有 2 家客户付了钱还没装，批准后装不了，会通知他们申请售后'], s), { lines: ['马上下架'], note: '有 2 家客户付了钱还没装，批准后装不了，会通知他们申请售后' });
  assert.match(splitStranded(['马上下架'], s).note, /2 个客户付了钱还没装，处理后装不了，可以申请退款/);
  assert.doesNotMatch(splitStranded([], { ...s, needPlan: false }).note, /装不了/);
  assert.deepEqual(splitStranded(['马上下架'], null), { lines: ['马上下架'], note: '' });
  assert.deepEqual(['PRODUCT_FORCE_DELETE', 'PRODUCT_RECALL', 'PRODUCT_OFF_SHELF'].map(mayStrand), [true, true, false]);
});

test('违规轻重能选哪几档', () => {
  const can = (code: string) => ['NONE', 'GENERAL', 'SEVERE'].filter((l) => levelAllowed(l, code));
  assert.deepEqual(can('QUALITY'), ['NONE', 'GENERAL', 'SEVERE']);
  assert.deepEqual(can('PARTNER_ASK'), ['NONE']);
  assert.deepEqual(can('MALWARE'), ['NONE', 'GENERAL', 'SEVERE']);
});

test('紧急只给三类原因的强制删除', () => {
  assert.ok(canUrgent('PRODUCT_FORCE_DELETE', 'MALWARE'));
  assert.ok(!canUrgent('PRODUCT_FORCE_DELETE', 'QUALITY'));
  assert.ok(!canUrgent('PRODUCT_OFF_SHELF', 'MALWARE'));
});

test('证据文件', () => {
  assert.equal(evidenceProblem({ name: 'a.PNG', size: 10 }, 0), '');
  assert.match(evidenceProblem({ name: 'a.exe', size: 10 }, 0), /只支持/);
  assert.match(evidenceProblem({ name: 'a.png', size: 0 }, 0), /空/);
  assert.match(evidenceProblem({ name: 'a.png', size: 51 * 1024 * 1024 }, 0), /50MB/);
  assert.match(evidenceProblem({ name: 'a.png', size: 1 }, MAX_EVIDENCE), /最多/);
});

test('剩余时间', () => {
  const now = Date.parse('2026-12-24T10:00:00+08:00');
  assert.equal(leftText('2026-12-24T10:30:00+08:00', now), '还剩 30 分钟');
  assert.equal(leftText('2026-12-25T10:00:00+08:00', now), '还剩 24 小时');
  assert.equal(leftText('2026-12-27T10:00:00+08:00', now), '还剩 3 天');
  assert.equal(leftText('2026-12-24T09:00:00+08:00', now), '已过期');
  assert.equal(leftText(null, now), '');
  assert.equal(leftText('乱写', now), '');
});

test('查不到的数量不当成 0', () => {
  assert.equal(countText('unknown', '家'), '没查到');
  assert.equal(countText(null), '没查到');
  assert.equal(countText(0, '家'), '0 家');
});

test('变化对比：两种格式都认，内部校验值不显示', () => {
  const st = (s: string) => ({ ON_SALE: '在售', OFF_SHELF: '已下架' })[s] ?? s;
  const want = [{ field: '状态', from: '在售', to: '已下架' }, { field: '价格', from: '¥10.00', to: '无' }];
  assert.deepEqual(diffLines([{ field: 'status', from: 'ON_SALE', to: 'OFF_SHELF' }, { field: 'price_cents', from: 1000, to: null }, { field: 'cas', from: 1, to: 2 }], st), want);
  assert.deepEqual(diffLines({ status: { before: 'ON_SALE', after: 'OFF_SHELF' }, price_cents: { before: 1000, after: null } }, st), want);
  assert.deepEqual(diffLines(null), []);
  assert.deepEqual(diffLines([{ field: 'holds', from: [], to: [{ kind: 'OFF' }] }]), [{ field: '平台限制', from: '无', to: '平台下架' }]);
});

test('角标只加这个页面里的', () => {
  assert.equal(todoTotal({ product_requests: 2, appeals: 1, reviews: 9, other_dual: '3', after_sales: 9, due_deletes: null }), 6);
  assert.equal(todoTotal(null), 0);
  assert.equal(todoTotal({ product_requests: 'unknown' }), 0);
});

test('处理后的提示', () => {
  assert.equal(decisionToast('approve', '设备巡检', true), '已批准，并通知伙伴：设备巡检');
  assert.equal(decisionToast('reject', '设备巡检', true), '已驳回：设备巡检');
});

test('没权限时写清缺哪个、找谁开', () => {
  assert.equal(permText('ops:market:appeal:edit'), '你没有『伙伴申诉处理』权限，请平台超级管理员在『员工与角色』里加上');
  assert.match(permText('ops:market:dispose:create|ops:market:dispose:approve'), /『伙伴商品发起处理』或『伙伴商品处理单批准』/);
  assert.match(permText(undefined), /你没有做这件事的权限/);
});
