/** 跑法（vueweb 目录下）：npx tsx --test src/views/platform-manage/sys-launch/components/launch-cards.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { LaunchItem } from '@/service/api/launch';
import { resolveChannels } from '../../../../components/billing/billing-channels';
import { CARD_META, checkForm, customerText, fieldPlaceholder, groupDigits, hostsText, initialForm, stateLabel } from './launch-cards';

const bank = CARD_META.BANK_TRANSFER;

test('密钥和掩码不会带进表单，留空表示不改', () => {
  const f = initialForm(CARD_META.WECHAT_PAY, {
    mch_id: { filled: true, text: '1900000001' },
    api_v3_key: { filled: true, text: '••••cdef' },
    private_key: { filled: true, text: '已填写' },
    serial_no: { filled: true, text: '••••9F01' },
  });
  assert.deepEqual([f.mch_id, f.api_v3_key, f.private_key, f.serial_no], ['1900000001', '', '', '']);
  const key = CARD_META.WECHAT_PAY.fields!.find((x) => x.key === 'private_key')!;
  assert.match(fieldPlaceholder(key, { filled: true, text: '已填写' }), /不改就留空/);
});

test('改账号必须两次一致；空格和横线不算不同', () => {
  const ok = { payee_name: '某公司', payee_account: '6222 0000 1111', payee_account_confirm: '622200001111', payee_bank: '某银行', payee_branch: '' };
  assert.deepEqual(checkForm('BANK_TRANSFER', bank, ok, {}), {});
  assert.ok(checkForm('BANK_TRANSFER', bank, { ...ok, payee_account_confirm: '622200001112' }, {}).payee_account_confirm);
  assert.ok(checkForm('BANK_TRANSFER', bank, { ...ok, payee_account_confirm: '' }, {}).payee_account_confirm);
  // 不改账号：留空就行
  assert.deepEqual(checkForm('BANK_TRANSFER', bank, { ...ok, payee_account: '', payee_account_confirm: '' }, { payee_account: { filled: true, text: '••••1111' } }), {});
});

test('账号分组、客户可见、多机文字', () => {
  assert.equal(groupDigits('622200001111'), '6222 0000 1111');
  const it = { item: 'WECHAT_PAY', state: 'OK', version: 1, fields: {}, customer_visible: true } as LaunchItem;
  assert.equal(customerText(it), '客户付款时能看到');
  assert.match(customerText({ ...it, pending_change: true }), /上一次/);
  assert.equal(customerText({ ...it, item: 'MAIL' }), '');
  const h = { host: 'a', ok: true, current: true, seen_at: '' };
  assert.match(hostsText({ ...it, hosts: [h, { ...h, current: false }] }), /1 台还没跟上/);
});

test('合作伙伴协议是一张只说明、不在这里填的卡', () => {
  assert.equal(CARD_META.AGREEMENT.title, '合作伙伴协议');
  assert.equal(CARD_META.AGREEMENT.fields, undefined);
});

test('停用过的写「已停用」，不写「已填未测」', () => {
  const it = { item: 'WECHAT_PAY', state: 'UNTESTED', version: 2, fields: {}, disabled: true } as unknown as LaunchItem;
  assert.equal(stateLabel(it).label, '已停用');
  assert.equal(stateLabel({ ...it, disabled: false }).label, '已填未测');
});

test('没开通的付款方式不显示；读不到时一个都不显示', () => {
  assert.deepEqual(resolveChannels(null), []);
  assert.deepEqual(
    resolveChannels([
      { code: 'BANK_TRANSFER', enabled: false },
      { code: 'ALIPAY', enabled: true },
    ]).map((c) => c.code),
    ['ALIPAY'],
  );
});
