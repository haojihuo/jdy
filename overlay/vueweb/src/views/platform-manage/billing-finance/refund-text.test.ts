import assert from 'node:assert/strict';
import test from 'node:test';
import { refundConfirmText, refundDoneText } from './refund-text';

// 跑法：npx tsx --test src/views/platform-manage/billing-finance/refund-text.test.ts

test('订单退款说清退到余额、收回什么', () => {
  const row = { kind: 'ORDER', channel: null, entitlement_action: 'REVOKE', entitlement_note: '通过后资源包剩余量作废' } as const;
  const text = refundConfirmText(row, '甲公司', '¥199.00');
  assert.equal(text, '通过后，¥199.00 立即退到「甲公司」的余额，不会退到银行卡、微信或支付宝。同时收回权益：资源包剩余量作废，收回后不能恢复。');
  assert.doesNotMatch(text, /原路/);
  assert.equal(refundDoneText(row, '¥199.00'), '已通过，¥199.00 已退到企业余额');
});

test('只退差价、没有可收回的、人工处理的各有说法', () => {
  const t = (entitlement_action: string, entitlement_note: string) => refundConfirmText({ kind: 'ORDER', entitlement_action, entitlement_note }, '甲', '¥1.00');
  assert.match(t('KEEP', '只退差价，套餐 / 资源包不动'), /只退差价，套餐和资源包不收回。$/);
  assert.match(t('GONE', '资源包已经用完或过期，没有可收回的权益'), /资源包已经用完或过期，没有可收回的权益。$/);
  assert.match(t('MANUAL', '不自动处理（平台后来改过这家企业的套餐），已由财务确认人工处理'), /系统不会自动收回权益/);
});

test('余额退回客户：线上渠道原路退，对公的要财务线下打款', () => {
  assert.match(refundConfirmText({ kind: 'PAYOUT', channel: 'WECHAT_PAY' }, '甲', '¥1.00'), /余额里扣掉，原路退回客户付款用的微信支付/);
  for (const channel of ['BANK_TRANSFER', 'ADMIN_CREDIT', null]) {
    const row = { kind: 'PAYOUT', channel } as const;
    assert.match(refundConfirmText(row, '甲', '¥1.00'), /系统不会自动打款，需要财务线下转回/);
    assert.match(refundDoneText(row, '¥1.00'), /请财务线下转回/);
  }
});

test('汇付扫码也是线上渠道；老版本接口不返回 kind 时按余额退回处理', () => {
  assert.match(refundConfirmText({ kind: 'PAYOUT', channel: 'HUIFU' }, '甲', '¥1.00'), /原路退回客户付款用的扫码支付/);
  assert.match(refundConfirmText({ channel: 'ALIPAY' }, '甲', '¥1.00'), /原路退回客户付款用的支付宝。已开通的套餐和资源包不受影响/);
});
