/** 跑法（vueweb 目录下）：npx tsx --test src/components/data-release/release-model.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { bannerView, freezeView, isBlocked, normalizeMe, overText } from './release-model';

const base = { active: true, grace: false, expired_on: '2027-01-05', paused: false, held: false, buffer_days: 60, export_unlimited: true, stay_free: { allowed: true, ok: true, over: [] }, can: { renew: true, stay_free: true }, level: 'warn', next_on: '2027-03-07', last_usable_on: '2027-03-06', days_left: 23 };
const me = (o: object = {}) => normalizeMe({ ...base, stage: 'BUFFER', ...o })!;

test('不知道就照现在的样子', () => {
  for (const v of [null, undefined, '', 'x', [], {}, { active: false }, { active: 'true', stage: 'KEPT' }, { active: 1, stage: 'KEPT' }, { active: true }, { active: true, stage: 'WHAT' }, { active: false, stage: 'KEPT' }]) {
    const m = normalizeMe(v);
    assert.equal(m, null);
    assert.equal(bannerView(m), null);
    assert.equal(isBlocked(m), false);
  }
});

test('天数和默认值都用接口给的', () => {
  assert.match(bannerView(me({ stage: 'UPCOMING', days_left: 7, buffer_days: 45 }))!.text, /还有 7 天到期.*45 天内未续费/);
  assert.doesNotMatch(bannerView(me({ stage: 'UPCOMING', days_left: 7, buffer_days: null }))!.text, /60|null/);
  const b = bannerView(me())!;
  assert.equal(b.tone, 'orange');
  assert.equal(b.closable, true);
  assert.match(b.text, /还有 23 天停用（最后一天是 2027-03-06）/);
  const red = bannerView(me({ level: 'danger', days_left: 3 }))!;
  assert.deepEqual([red.tone, red.closable], ['red', false]);
  assert.match(red.text, /停用后所有人都不能使用/);
});

test('任何阶段都不再说数据不会删除，也不出 null', () => {
  for (const stage of ['UPCOMING', 'BUFFER', 'KEPT', 'PURGING', 'PURGED']) {
    for (const o of [{}, { days_left: null, next_on: null, last_usable_on: null, buffer_days: null }, { held: true }, { paused: true }, { days_left: 0 }, { days_left: -3 }, { can: {} }, { grace: true }]) {
      const m = me({ stage, ...o });
      const all = [bannerView(m)!.text, ...Object.values(freezeView(m)).flat()].join('|');
      assert.doesNotMatch(all, /不会删除|null|undefined|NaN|还有 0 天|-3/);
    }
  }
});

test('被挡住、暂停时不报停用倒计时', () => {
  assert.match(bannerView(me({ held: true, hold_text: ['有 1 笔转账待审核'] }))!.text, /有 1 笔转账待审核，办完之前先不停用/);
  assert.doesNotMatch(bannerView(me({ held: true }))!.text, /23 天/);
  assert.match(bannerView(me({ paused: true, level: 'danger' }))!.text, /平台已暂停/);
  assert.match(freezeView(me({ stage: 'KEPT', paused: true })).big, /先保留/);
});

test('冻结页：管理员能续费，普通员工只看到联系管理员，清除中不能续费', () => {
  const a = freezeView(me({ stage: 'KEPT', days_left: 88, next_on: '2027-05-10', approvals_paused: 6 }));
  assert.equal(a.big, '88 天后（2027-05-10）数据将被彻底清除，无法恢复');
  assert.ok(a.renew && a.stayFree && a.lines[0].includes('6 条'));
  assert.deepEqual(freezeView(me({ stage: 'KEPT', can: { renew: false }, days_left: 88 })), { title: '服务已停用', big: '', lines: ['请联系贵公司管理员。'], renew: false, stayFree: false });
  for (const stage of ['PURGING', 'PURGED']) assert.equal(freezeView(me({ stage })).renew, false);
  assert.equal(isBlocked(me()), false);
  assert.equal(isBlocked(me({ stage: 'KEPT' })), true);
});

test('改用免费版：不允许时不给按钮；查不到的用量不写成 0', () => {
  assert.equal(me({ stay_free: { allowed: false } }).can.stay_free, false);
  assert.equal(me({ stay_free: null }).can.stay_free, false);
  assert.equal(me({ stay_free: { allowed: true, ok: false, reason: 'STAY_FREE_DISABLED' } }).can.stay_free, false);
  assert.equal(me({ stay_free: { allowed: true, ok: false, reason: 'STAY_FREE_UNKNOWN' } }).stay_free!.unknown, true);
  assert.equal(overText({ key: 'a', label: '单据数', limit: 5000, used: 12000 }), '单据数：免费版最多 5,000，现在 12,000，要先减少 7,000');
  assert.match(overText({ key: 'a', label: '附件', limit: 1, used: null }), /没查到/);
});
