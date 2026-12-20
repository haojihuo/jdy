import assert from 'node:assert/strict';
import test from 'node:test';
import {
  flattenPlatformGroupedUsers,
  formatPlatformDeliveryCount,
  formatPlatformGroupedRecipient,
  parsePlatformGroupedSendRecordPage,
  resolveAutoDeliveryCompany,
} from './platform-grouped-send-record';

const summary = {
  batches: 1,
  success_users: 1,
  success_deliveries: 2,
  sent: 2,
  failed: 0,
  skipped: 0,
  read: 1,
  unread: 1,
  target_companies: 2,
  legacy_records: 0,
  failed_companies: [],
};

test('接收人姓名叫管理员时仍明确展示其超级管理员身份', () => {
  assert.equal(
    formatPlatformGroupedRecipient({
      user_id: '258',
      user_name: '管理员',
      companies: [{ company_id: 18, user_name: '管理员', role: 'super_admin' }],
    }),
    '管理员（超级管理员）',
  );
});

test('成功投递与失败企业用不同量词，不把失败企业算成消息', () => {
  assert.equal(
    formatPlatformDeliveryCount({ ...summary, failed: 1, skipped: 2 }),
    '成功投递 2 条，失败 1 项，跳过 2 项',
  );
});

test('按单家企业展示角色，不把超管和管理员糊在一起', () => {
  const user = {
    user_id: '258',
    user_name: '张三',
    companies: [
      { company_id: 18, user_name: '张三', role: 'super_admin' },
      { company_id: 19, user_name: '张三', role: 'admin' },
    ],
  };
  assert.equal(formatPlatformGroupedRecipient(user, user.companies[0]), '张三（超级管理员）');
  assert.equal(formatPlatformGroupedRecipient(user, user.companies[1]), '张三（管理员）');
});

test('group=user 读取 list/summary，并把同一人的多次投递保留在批次数据中', () => {
  const page = parsePlatformGroupedSendRecordPage({
    group: 'user',
    total: 1,
    page: 1,
    list: [
      {
        user_id: '258',
        iam_user_id: '1',
        user_name: '管理员',
        snapshot: true,
        companies: [
          { company_id: 18, user_name: '管理员', role: 'super_admin' },
          { company_id: 19, user_name: '管理员', role: 'admin' },
        ],
        deliveries: [
          {
            recordid: 801,
            batch_id: 'batch-1',
            sent_at: '2026-10-27 11:30:10',
            status: 'sent',
            used: '1',
          },
          {
            recordid: 802,
            batch_id: 'batch-2',
            sent_at: '2026-10-28 11:30:10',
            status: 'sent',
            used: '0',
          },
        ],
      },
    ],
    summary,
  });
  assert.ok(page);
  assert.equal(page.summary.success_users, 1);
  assert.equal(page.summary.success_deliveries, 2);
  assert.equal(formatPlatformDeliveryCount(page.summary), '成功投递 2 条');
  const records = flattenPlatformGroupedUsers(page.list);
  // 2 家企业 × 2 次投递仍只有 2 条真实投递；身份快照另存，不伪造归属。
  assert.equal(records.length, 2);
  assert.equal(records[0]?.adminid, '258');
  assert.equal(records[0]?.recipient_name, '管理员');
  assert.equal(records[0]?.recipient_role, undefined);
  assert.deepEqual(records[0]?.target_companies, []);
  assert.deepEqual(
    records[0]?.associated_companies?.map((item) => [item.company_id, item.role]),
    [
      [18, 'super_admin'],
      [19, 'admin'],
    ],
  );
  assert.equal(records[1]?.recordid, 802);
  assert.equal(records[1]?.used, '0');
});

test('指定企业投递只有后端明确返回企业 ID 时才绑定该企业身份', () => {
  const [record] = flattenPlatformGroupedUsers([
    {
      user_id: 258,
      user_name: '张三',
      companies: [
        { company_id: 18, user_name: '张三', role: 'super_admin' },
        { company_id: 19, user_name: '张三', role: 'admin' },
      ],
      deliveries: [{ recordid: 900, target_company_id: 19, status: 'sent' }],
    },
  ]);
  assert.equal(record?.recordid, 900);
  assert.deepEqual(
    record?.target_companies?.map((item) => item.company_id),
    [19],
  );
  assert.equal(record?.recipient_role, '管理员');
  assert.equal(record?.associated_companies?.length, 2);
});

test('同一账号在两家指定企业各有一条记录时，分别保留记录 ID 和已读状态', () => {
  const records = flattenPlatformGroupedUsers([
    {
      user_id: 258,
      user_name: '张三',
      companies: [
        { company_id: 18, role: 'super_admin' },
        { company_id: 19, role: 'admin' },
      ],
      deliveries: [
        { recordid: 992, target_company_id: 18, used: '1' },
        { recordid: 993, target_company_id: 19, used: '0' },
      ],
    },
  ]);
  assert.deepEqual(
    records.map((record) => ({
      id: record.recordid,
      company: record.target_company_id,
      read: record.used,
    })),
    [
      { id: 992, company: '18', read: '1' },
      { id: 993, company: '19', read: '0' },
    ],
  );
});

test('平台库企业 ID 0 不当作目标；单次投递仍保留发送时命中的企业', () => {
  const [record] = flattenPlatformGroupedUsers([
    {
      user_id: 258,
      companies: [{ company_id: 18, role: 'admin' }],
      deliveries: [{ recordid: 901, target_company_id: 0 }],
    },
  ]);
  assert.deepEqual(
    record?.target_companies?.map((company) => company.company_id),
    [18],
  );
  assert.equal(record?.target_company_id, undefined);
});

test('历史记录没有身份快照时只保留 user_id，不用任务配置伪造姓名与企业', () => {
  const rows = flattenPlatformGroupedUsers([
    {
      user_id: '267',
      user_name: null,
      snapshot: false,
      companies: [],
      deliveries: [{ recordid: 724, status: 'sent', sent_at: '2026-10-27 11:30:15' }],
    },
  ]);
  assert.equal(rows[0]?.adminid, '267');
  assert.equal(rows[0]?.recipient_name, undefined);
  assert.deepEqual(rows[0]?.target_companies, []);
});

test('group=row 或缺 summary 时拒绝当成按人详情，避免显示假 0 人', () => {
  assert.equal(
    parsePlatformGroupedSendRecordPage({ group: 'row', list: [], total: 0, summary }),
    null,
  );
  assert.equal(parsePlatformGroupedSendRecordPage({ group: 'user', list: [], total: 0 }), null);
});

test('自动消息归属：优先投递企业，其次单家快照，再次单家批次，不硬拼多家', () => {
  const user = {
    user_id: 4,
    user_name: '叶子',
    companies: [{ company_id: 17, company_name: '知叶计', user_name: '叶子', role: 'super_admin' }],
  };
  assert.deepEqual(
    resolveAutoDeliveryCompany(user, { recordid: 1006, target_company_id: 17 }, []),
    user.companies[0],
  );
  assert.deepEqual(resolveAutoDeliveryCompany(user, { recordid: 1006 }, []), user.companies[0]);
  assert.equal(
    resolveAutoDeliveryCompany(
      {
        user_id: 4,
        companies: [
          { company_id: 17, role: 'super_admin' },
          { company_id: 18, role: 'admin' },
        ],
      },
      { recordid: 1006 },
      [],
    ),
    null,
  );
  assert.equal(
    resolveAutoDeliveryCompany(
      {
        user_id: 4,
        companies: [
          { company_id: 17, company_name: '知叶计', role: 'super_admin' },
          { company_id: 18, role: 'admin' },
        ],
      },
      { recordid: 1006 },
      [17],
    )?.company_id,
    17,
  );
  // 无身份快照时，单家批次仍能回落到批次企业 ID，避免整列「待核实」
  assert.equal(
    resolveAutoDeliveryCompany({ user_id: 4, companies: [] }, { recordid: 1006 }, [17])?.company_id,
    '17',
  );
  assert.equal(
    resolveAutoDeliveryCompany({ user_id: 268, companies: [] }, { recordid: 1007 }, [17, 18]),
    null,
  );
});
