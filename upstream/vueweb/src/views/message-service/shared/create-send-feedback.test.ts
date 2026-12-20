import assert from 'node:assert/strict';
import test from 'node:test';
import { formatCreateSendSuccessMessage } from './create-send-feedback';

test('服务号请求成功不等同于微信实际发送成功', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      immediate: { sent: 1, failed: 0 },
      serviceAccountRequested: true,
    }),
    { type: 'success', message: '发送请求已完成，服务号结果请在详情查看' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      immediate: { sent: 1, failed: 1 },
      serviceAccountRequested: true,
    }),
    { type: 'warning', message: '部分发送结果待确认，请在详情核对，暂勿重发' },
  );
});

test('即时发送失败或超时不能催用户复用，避免实际发出后重复投递', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({ wantImmediate: true, immediate: { sent: 0, failed: 1 } }),
    { type: 'warning', message: '发送结果待确认，请在详情核对，暂勿重发' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({ wantImmediate: true, immediatePending: true }),
    { type: 'warning', message: '发送结果待确认，请在详情核对，暂勿重发' },
  );
});

test('仅站内信仍沿用原有即时发送反馈', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({ wantImmediate: true, immediate: { sent: 1, failed: 0 } }),
    { type: 'success', message: '发送成功' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      immediate: { sent: 1, failed: 0 },
      verifiedChannelStates: [{ inbox: 'failed' }],
    }),
    { type: 'warning', message: '站内信发送失败，详情可查' },
  );
});

test('即时接口误报失败时，未经发送记录核实不能把两个渠道判成失败', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      serviceAccountRequested: true,
      immediatePending: true,
      immediate: {
        sent: 0,
        failed: 1,
        channelStates: [{ inbox: 'failed', weixin: 'failed' }],
      },
    }),
    { type: 'warning', message: '发送结果待确认，请在详情核对，暂勿重发' },
  );
});

test('真实记录优先于即时接口回包，服务号待回执不冒充已送达', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      serviceAccountRequested: true,
      immediate: {
        sent: 0,
        failed: 1,
        channelStates: [{ inbox: 'failed', weixin: 'failed' }],
      },
      verifiedChannelStates: [{ inbox: 'success', weixin: 'pending' }],
    }),
    { type: 'success', message: '站内信已发送；服务号已受理，待回执，详情可查' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      serviceAccountRequested: true,
      immediate: {
        sent: 0,
        failed: 1,
        channelStates: [{ inbox: 'failed', weixin: 'failed' }],
      },
      verifiedChannelStates: [{ inbox: 'success', weixin: 'failed' }],
    }),
    { type: 'warning', message: '站内信已发送；服务号发送失败，详情可查' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      serviceAccountRequested: true,
      immediate: { sent: 0, failed: 1 },
      verifiedChannelStates: [{ inbox: 'success', weixin: 'sent' }],
    }),
    { type: 'success', message: '站内信已发送；服务号已发送，详情可查' },
  );
});

test('服务号单渠道与旧接口缺少 channel_state 时不误报成功', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      serviceAccountRequested: true,
      immediate: { sent: 1, failed: 0 },
      verifiedChannelStates: [{ weixin: 'sent' }],
    }),
    { type: 'success', message: '服务号已发送，详情可查' },
  );
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      serviceAccountRequested: true,
      immediate: { sent: 1, failed: 0, channelStates: [null] },
    }),
    { type: 'success', message: '发送请求已完成，服务号结果请在详情查看' },
  );
});

test('服务号未绑定时如实说明未发送，站内信成功不被掩盖', () => {
  assert.deepEqual(
    formatCreateSendSuccessMessage({
      wantImmediate: true,
      inboxRequested: true,
      serviceAccountRequested: true,
      immediate: { sent: 1, failed: 0 },
      verifiedChannelStates: [{ inbox: 'success', weixin: 'skipped' }],
    }),
    { type: 'warning', message: '站内信已发送；服务号未发送，详情可查' },
  );
});
