import assert from 'node:assert/strict';
import test from 'node:test';
import {
  enterpriseRowNeedsExpand,
  expandPlatformBatchRecipientRows,
  filterPlatformBatchRecipients,
  formatEnterpriseAccountScope,
  formatEnterpriseReadSummary,
  formatEnterpriseRoleScope,
  formatPlatformBatchCompanyRole,
  formatPlatformBatchCompanyScope,
  groupPlatformBatchRecipientsByEnterprise,
} from './platform-batch-recipient-rows';

test('一条消息命中两家企业时展示两行，但原始投递仍只有一条', () => {
  const recipients = [
    {
      id: 'record-992',
      adminId: '258',
      accountName: '企业管理员',
      targetCompanyIds: ['22', '18'],
      associatedCompanies: [
        { id: '22', name: '甲企业', role: '超级管理员', accountName: '甲管理员', isTarget: true },
        { id: '18', name: '乙企业', role: '管理员', accountName: '乙管理员', isTarget: true },
      ],
      sendSummary: '维护通知',
    },
  ];
  const rows = expandPlatformBatchRecipientRows(recipients);
  assert.equal(recipients.length, 1);
  assert.equal(rows.length, 2);
  assert.deepEqual(
    rows.map((row) => [row.companyName, row.companyRole, row.accountDisplayName, row.id]),
    [
      ['甲企业', '超级管理员', '甲管理员', 'record-992'],
      ['乙企业', '管理员', '乙管理员', 'record-992'],
    ],
  );
});

test('按企业聚合后：一家企业多账号才展开；未读仍按投递条数', () => {
  const recipients = [
    {
      id: 'record-1',
      adminId: '258',
      accountName: '账号 A',
      readStatus: 'unread',
      targetCompanyIds: ['18', '22'],
      associatedCompanies: [
        { id: '18', name: '甲企业', role: '超级管理员', accountName: '账号 A', isTarget: true },
        { id: '22', name: '乙企业', role: '管理员', accountName: '账号 A', isTarget: true },
      ],
    },
    {
      id: 'record-2',
      adminId: '267',
      accountName: '账号 B',
      readStatus: 'unread',
      targetCompanyIds: ['18'],
      associatedCompanies: [
        { id: '18', name: '甲企业', role: '管理员', accountName: '账号 B', isTarget: true },
      ],
    },
  ];
  assert.equal(recipients.filter((item) => item.readStatus === 'unread').length, 2);

  const enterprises = groupPlatformBatchRecipientsByEnterprise(recipients);
  assert.equal(enterprises.length, 2);
  const companyA = enterprises.find((row) => row.companyName === '甲企业');
  const companyB = enterprises.find((row) => row.companyName === '乙企业');
  assert.equal(companyA?.accounts.length, 2);
  assert.equal(companyB?.accounts.length, 1);
  assert.equal(enterpriseRowNeedsExpand(companyA!), true);
  assert.equal(enterpriseRowNeedsExpand(companyB!), false);
  assert.equal(formatEnterpriseAccountScope(companyA!), '2 个账号');
  assert.equal(formatEnterpriseAccountScope(companyB!), '账号 A');
  assert.equal(formatEnterpriseRoleScope(companyB!), '管理员');
  assert.equal(formatEnterpriseReadSummary(companyA!), '未读 2');
  assert.equal(formatEnterpriseReadSummary(companyB!), '未读');
});

test('跨批次缺少投递企业归属时，不把全部账号关联企业伪装成当前批次目标', () => {
  const rows = expandPlatformBatchRecipientRows([
    {
      id: 'record-993',
      adminId: '258',
      accountName: '企业管理员',
      targetCompanyIds: [],
      associatedCompanies: [
        { id: '22', name: '甲企业', role: '超级管理员', accountName: '甲管理员', isTarget: false },
        { id: '18', name: '乙企业', role: '管理员', accountName: '乙管理员', isTarget: false },
      ],
    },
  ]);
  assert.equal(rows.length, 1);
  assert.equal(rows[0]?.companyName, '本批目标企业待核实');
  assert.equal(rows[0]?.companyMatchKnown, false);
});

test('发送快照缺企业名称时，使用按企业 ID 解析的客户目录名称', () => {
  const rows = expandPlatformBatchRecipientRows([
    {
      id: 'record-994',
      adminId: '258',
      accountName: '企业管理员',
      targetCompanyIds: ['22'],
      targetCompanyNames: { '22': '甲企业' },
      associatedCompanies: [],
    },
  ]);
  assert.equal(rows[0]?.companyName, '甲企业');
});

test('同一家企业的账号 A 和账号 B 保持两行，不拼到一个格子', () => {
  const rows = expandPlatformBatchRecipientRows(
    ['A', 'B'].map((account, index) => ({
      id: `record-${index}`,
      adminId: String(index + 1),
      accountName: `账号 ${account}`,
      targetCompanyIds: ['22'],
      associatedCompanies: [
        {
          id: '22',
          name: '甲企业',
          role: '管理员',
          accountName: `账号 ${account}`,
          isTarget: true,
        },
      ],
    })),
  );
  assert.deepEqual(
    rows.map((row) => [row.companyName, row.accountDisplayName, row.adminId]),
    [
      ['甲企业', '账号 A', '1'],
      ['甲企业', '账号 B', '2'],
    ],
  );
});

test('搜索只按企业和账号，不按角色命中', () => {
  const recipients = [
    {
      id: 'record-A',
      adminId: '258',
      accountName: '账号 A',
      targetCompanyIds: ['18', '22'],
      associatedCompanies: [
        { id: '18', name: '甲企业', role: '超级管理员', accountName: '账号 A', isTarget: true },
        { id: '22', name: '乙企业', role: '管理员', accountName: '账号 A', isTarget: true },
      ],
    },
    {
      id: 'record-B',
      adminId: '267',
      accountName: '账号 B',
      targetCompanyIds: ['18'],
      associatedCompanies: [
        { id: '18', name: '甲企业', role: '管理员', accountName: '账号 B', isTarget: true },
      ],
    },
  ];
  assert.deepEqual(
    filterPlatformBatchRecipients(recipients, '乙企业').map((item) => item.id),
    ['record-A'],
  );
  assert.deepEqual(
    filterPlatformBatchRecipients(recipients, '账号 B').map((item) => item.id),
    ['record-B'],
  );
  assert.deepEqual(
    filterPlatformBatchRecipients(recipients, '超级管理员').map((item) => item.id),
    [],
  );
});

test('旧账号主表格式函数仍保留兼容', () => {
  const base = { id: 'record-1', adminId: '258', accountName: '账号 A' };
  const single = {
    ...base,
    targetCompanyIds: ['18'],
    associatedCompanies: [
      { id: '18', name: '甲企业', role: '管理员', accountName: '账号 A', isTarget: true },
    ],
  };
  assert.equal(formatPlatformBatchCompanyScope(single), '甲企业');
  assert.equal(formatPlatformBatchCompanyRole(single), '管理员');
  assert.equal(
    formatPlatformBatchCompanyScope({ ...base, targetCompanyIds: ['18', '22'] }),
    '2 家企业（展开查看）',
  );
});
