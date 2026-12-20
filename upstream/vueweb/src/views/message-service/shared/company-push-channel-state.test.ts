import assert from 'node:assert/strict';
import test from 'node:test';
import { pickCompanyPushChannelState } from './company-push-channel-state';

test('站内信成功且服务号待回执时保留两种渠道结果', () => {
  assert.deepEqual(
    pickCompanyPushChannelState({
      ok: true,
      channel_state: { inbox: 'success', weixin: 'pending' },
      weixin: { state: 'pending', message: '服务号已受理，待回执' },
    }),
    { inbox: 'success', weixin: 'pending' },
  );
});

test('外层失败时仍能读取部分成功的渠道结果，兼容嵌套包络', () => {
  assert.deepEqual(
    pickCompanyPushChannelState({
      ok: false,
      data: { channel_state: { inbox: 'success', weixin: 'failed' } },
    }),
    { inbox: 'success', weixin: 'failed' },
  );
  assert.deepEqual(pickCompanyPushChannelState({ weixin: { state: 'sent' } }), {
    inbox: undefined,
    weixin: 'sent',
  });
  assert.equal(pickCompanyPushChannelState({ ok: true }), null);
});
