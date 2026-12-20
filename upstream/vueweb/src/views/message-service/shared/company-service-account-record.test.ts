import assert from 'node:assert/strict';
import test from 'node:test';
import {
  isServiceAccountOnlyRecord,
  markAmbiguousServiceAccountHistory,
  normalizeCompanyPushChannels,
  pickServiceAccountResult,
  toCrontabCompanyPushChannels,
} from './company-service-account-record';

test('服务号与后端微信渠道双向对齐，旧任务回显仍称服务号', () => {
  assert.deepEqual(normalizeCompanyPushChannels('站内信,微信'), ['站内信', '服务号']);
  assert.deepEqual(normalizeCompanyPushChannels('微信,服务号'), ['服务号']);
  assert.deepEqual(normalizeCompanyPushChannels(''), ['站内信']);
  assert.deepEqual(toCrontabCompanyPushChannels(['站内信', '服务号']), ['站内信', '微信']);
});

test('逐人服务号状态不把待发送或未发送当成成功', () => {
  assert.deepEqual(pickServiceAccountResult({ weixin_status: 'pending' }), {
    status: 'pending',
    label: '处理中',
    error: '',
    pushId: '',
  });
  assert.deepEqual(
    pickServiceAccountResult({
      weixin_status: 'pending',
      weixin_status_label: '待发送',
      weixin_push_id: '7',
    }),
    { status: 'pending', label: '已受理，待回执', error: '', pushId: '7' },
  );
  assert.equal(pickServiceAccountResult({ weixin_status: 'sent' })?.label, '已发送');
  assert.equal(pickServiceAccountResult({ weixin_status: 'partial' })?.label, '部分成功');
  assert.deepEqual(
    pickServiceAccountResult({
      weixin_status: 'failed',
      weixin_push_id: 'push-1',
      weixin_error: '不支持图文',
    }),
    {
      status: 'failed',
      label: '发送失败',
      error: '不支持图文',
      pushId: 'push-1',
    },
  );
  assert.equal(pickServiceAccountResult({ weixin_status: 'skipped' })?.label, '未发送');
  assert.equal(pickServiceAccountResult({}), null);
});

test('仅服务号合成行不计为站内信未读', () => {
  assert.equal(isServiceAccountOnlyRecord({ channel: '微信', adminid: '12' }), true);
  assert.equal(isServiceAccountOnlyRecord({ channel: '微信', recordid: '45' }), false);
  assert.equal(isServiceAccountOnlyRecord({ recordid: '45' }), false);
});

test('同人多批误共用微信推送 ID 时旧批结果不冒充最新状态', () => {
  const batches = [
    {
      index: 1,
      recipients: [
        {
          adminId: '12',
          serviceAccount: pickServiceAccountResult({
            weixin_status: 'sent',
            weixin_push_id: 'push-2',
          }),
        },
      ],
    },
    {
      index: 2,
      recipients: [
        {
          adminId: '12',
          serviceAccount: pickServiceAccountResult({
            weixin_status: 'sent',
            weixin_push_id: 'push-2',
          }),
        },
      ],
    },
  ];
  const result = markAmbiguousServiceAccountHistory(batches);
  assert.equal(result[0].recipients[0].serviceAccount?.label, '历史结果待核对');
  assert.equal(result[1].recipients[0].serviceAccount?.label, '已发送');
  assert.equal(
    markAmbiguousServiceAccountHistory([
      {
        index: 1,
        recipients: [
          {
            adminId: '12',
            serviceAccount: pickServiceAccountResult({
              weixin_status: 'failed',
              weixin_push_id: 'push-1',
            }),
          },
        ],
      },
      batches[1],
    ])[0].recipients[0].serviceAccount?.label,
    '发送失败',
  );
});
