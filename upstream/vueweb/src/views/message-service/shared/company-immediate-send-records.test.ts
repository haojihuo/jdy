import assert from 'node:assert/strict';
import test from 'node:test';
import type { SendRecordItem } from '../api/send-record';
import {
  verifyCompanyImmediateSendRecords,
  waitForCompanyImmediateSendRecords,
} from './company-immediate-send-records';

const sentRecord: SendRecordItem = {
  id: 46,
  recordid: 2512,
  taskmessage_id: '46',
  adminid: '216',
  batch_id: '20261106154650-d1ab0164',
  weixin_push_id: '11',
  weixin_status: 'sent',
};

test('任务 46 的真实记录覆盖即时接口的失败回包', () => {
  assert.deepEqual(
    verifyCompanyImmediateSendRecords({
      adminIds: ['216'],
      channels: ['站内信', '服务号'],
      records: [sentRecord],
    }),
    {
      channelStates: [{ inbox: 'success', weixin: 'sent' }],
      allFinal: true,
      hasRecord: true,
    },
  );
});

test('只有部分收件人有记录时不谎称整批成功或失败', () => {
  const result = verifyCompanyImmediateSendRecords({
    adminIds: ['216', '218'],
    channels: ['站内信', '服务号'],
    records: [sentRecord],
  });
  assert.equal(result.channelStates, null);
  assert.equal(result.hasRecord, true);
});

test('任务摘要行没有真实投递记录时不把任务标成已执行', () => {
  const result = verifyCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    records: [{ id: 46, taskmessage_id: '46', adminid: '216' }],
  });
  assert.equal(result.hasRecord, false);
  assert.equal(result.channelStates, null);
});

test('有发送记录 ID 但记录明确失败时，不把站内信判成成功', () => {
  assert.deepEqual(
    verifyCompanyImmediateSendRecords({
      adminIds: ['216'],
      channels: ['站内信', '服务号'],
      records: [{ ...sentRecord, result: '站内信发送失败' }],
    }).channelStates,
    [{ inbox: 'failed', weixin: 'sent' }],
  );
});

test('服务号 pending 需要推送 ID 才能确认已受理，仍不是送达终态', () => {
  const withId = verifyCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    records: [{ ...sentRecord, weixin_status: 'pending' }],
  });
  assert.deepEqual(withId.channelStates, [{ inbox: 'success', weixin: 'pending' }]);
  assert.equal(withId.allFinal, false);

  const withoutId = verifyCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    records: [{ ...sentRecord, weixin_push_id: '', weixin_status: 'pending' }],
  });
  assert.equal(withoutId.channelStates, null);
});

test('明确未发送和失败的记录不被当成服务号成功', () => {
  for (const status of ['skipped', 'failed'] as const) {
    const result = verifyCompanyImmediateSendRecords({
      adminIds: ['216'],
      channels: ['站内信', '服务号'],
      records: [{ ...sentRecord, weixin_push_id: '', weixin_status: status }],
    });
    assert.deepEqual(result.channelStates, [{ inbox: 'success', weixin: status }]);
    assert.equal(result.allFinal, true);
  }
});

test('仅服务号合成行的任务 id 不能冒充站内信记录 id', () => {
  const serviceOnly = { ...sentRecord, channel: '微信', recordid: undefined };
  assert.equal(
    verifyCompanyImmediateSendRecords({
      adminIds: ['216'],
      channels: ['站内信', '服务号'],
      records: [serviceOnly],
    }).channelStates,
    null,
  );
  assert.deepEqual(
    verifyCompanyImmediateSendRecords({
      adminIds: ['216'],
      channels: ['服务号'],
      records: [serviceOnly],
    }).channelStates,
    [{ weixin: 'sent' }],
  );
});

test('接口开始无记录，稍后落库时等到真实结果', async () => {
  let calls = 0;
  const result = await waitForCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    waitMs: 100,
    intervalMs: 1,
    loadRecords: async () => {
      calls += 1;
      return calls === 1 ? [] : [sentRecord];
    },
  });
  assert.equal(calls, 2);
  assert.deepEqual(result.channelStates, [{ inbox: 'success', weixin: 'sent' }]);
});

test('短暂返回空列表不抹掉已查询到的服务号待回执状态', async () => {
  let calls = 0;
  const result = await waitForCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    waitMs: 3,
    intervalMs: 1,
    loadRecords: async () => {
      calls += 1;
      return calls === 1 ? [{ ...sentRecord, weixin_status: 'pending' }] : [];
    },
  });
  assert.deepEqual(result.channelStates, [{ inbox: 'success', weixin: 'pending' }]);
  assert.equal(result.allFinal, false);
});

test('多人部分投递后接口短暂返回空列表，仍保留已看到的发送证据', async () => {
  let calls = 0;
  const result = await waitForCompanyImmediateSendRecords({
    adminIds: ['216', '218'],
    channels: ['站内信', '服务号'],
    waitMs: 15,
    intervalMs: 1,
    loadRecords: async () => {
      calls += 1;
      return calls === 1 ? [sentRecord] : [];
    },
  });
  assert.ok(calls > 1);
  assert.equal(result.hasRecord, true);
  assert.equal(result.channelStates, null);
});

test('同一投递记录由待回执更新为成功时使用新状态', async () => {
  let calls = 0;
  const result = await waitForCompanyImmediateSendRecords({
    adminIds: ['216'],
    channels: ['站内信', '服务号'],
    waitMs: 100,
    intervalMs: 1,
    loadRecords: async () => {
      calls += 1;
      return [{ ...sentRecord, weixin_status: calls === 1 ? 'pending' : 'sent' }];
    },
  });
  assert.equal(result.allFinal, true);
  assert.deepEqual(result.channelStates, [{ inbox: 'success', weixin: 'sent' }]);
});
