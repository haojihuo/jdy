import assert from 'node:assert/strict';
import { test } from 'node:test';
import { collectPlatformCompanyDirectory } from './platform-company-directory';

function page(ids: number[], total: number) {
  return {
    page: 1,
    limit: 50,
    total,
    items: ids.map((id) => ({ company_id: id, company_name: `企业${id}` })),
  };
}

test('全部企业目录恰好达到上限时仍可完整展开', async () => {
  const companies = await collectPlatformCompanyDirectory(async () => page([1, 2], 2), 2, true);
  assert.deepEqual(
    companies.map((item) => item.id),
    ['1', '2'],
  );
});

test('全部企业目录超过上限时阻止部分发送', async () => {
  await assert.rejects(
    collectPlatformCompanyDirectory(async () => page([1, 2], 3), 2, true),
    /超过即时发送可完整核对/,
  );
});

test('接口报告的企业总数多于实际分页结果时阻止部分发送', async () => {
  await assert.rejects(
    collectPlatformCompanyDirectory(async () => page([1, 2], 3), 5, true),
    /企业目录不完整/,
  );
});
