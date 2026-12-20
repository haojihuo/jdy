import assert from 'node:assert/strict';
import { test } from 'node:test';
import { matchesPushTaskKeyword } from './search-keyword';

const allCompanyTask = {
  title: '周期提醒',
  taskNo: 'TASK-1',
  enterprise: '全部企业',
};
const specifiedCompanyTask = {
  title: '定向通知',
  taskNo: 'TASK-2',
  enterprise: '指定企业（1 家）',
};

test('模糊匹配任务名称和详情接收企业名的快照', () => {
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', '周期'), true);
  assert.equal(
    matchesPushTaskKeyword(
      { ...specifiedCompanyTask, enterpriseNamesSnapshot: '天津盛世安泰科技有限公司' },
      '',
      '盛世安泰',
    ),
    true,
  );
});

test('旧任务无名称快照时仍可按批量解析出的企业名搜索', () => {
  assert.equal(
    matchesPushTaskKeyword(specifiedCompanyTask, '天津盛世安泰科技有限公司', '盛世安泰'),
    true,
  );
});

test('全部企业范围按同一模糊规则匹配，但具体企业名不扩大命中全部企业任务', () => {
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', '全部企业'), true);
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', '全部'), true);
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', '企业'), true);
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', '盛世安泰'), false);
  assert.equal(matchesPushTaskKeyword(specifiedCompanyTask, '', '全部企业'), false);
});

test('任务编号、指定企业范围标签和企业数量均不参与搜索', () => {
  assert.equal(matchesPushTaskKeyword(allCompanyTask, '', 'TASK-1'), false);
  assert.equal(matchesPushTaskKeyword(specifiedCompanyTask, '', '指定企业'), false);
  assert.equal(matchesPushTaskKeyword(specifiedCompanyTask, '', '1'), false);
});

test('任务名称本身含数字时仍按名称正常命中', () => {
  assert.equal(matchesPushTaskKeyword({ ...specifiedCompanyTask, title: '测试01' }, '', '1'), true);
  assert.equal(matchesPushTaskKeyword(specifiedCompanyTask, '', '无关词'), false);
});
