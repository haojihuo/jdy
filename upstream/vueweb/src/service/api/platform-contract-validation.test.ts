import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { Script } from 'node:vm';
import ts from 'typescript';
import * as validation from './platform-contract-validation';

test('合同编号按后端字符数校验 64 字符边界，保留空编号行为', () => {
  for (const value of ['', null, undefined, 'A'.repeat(64), '合'.repeat(64), '😀'.repeat(64)]) {
    assert.equal(validation.contractNoLengthError(value), null);
  }
  for (const value of ['A'.repeat(65), '合'.repeat(65), '😀'.repeat(65)]) {
    assert.match(validation.contractNoLengthError(value) ?? '', /64/);
  }
  assert.equal(validation.contractNoLengthError(`  ${'A'.repeat(64)}  `), null);
});

test('新增和编辑接口只接受有效合同响应，HTTP 成功的错误对象也不能误报成功', async () => {
  const source = readFileSync(new URL('./platform-contracts.ts', import.meta.url), 'utf8');
  const code = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  let data: unknown;
  const axios = {
    post: async () => ({ data }),
    put: async () => ({ data }),
  };
  const module = { exports: {} as any };
  const requireMock = (name: string) => {
    if (name === 'axios') return { default: axios };
    if (name.endsWith('/service')) return { getServiceBaseURL: () => '' };
    if (name.endsWith('/shared')) return { getAuthorization: () => '' };
    if (name.endsWith('platform-contract-validation')) return validation;
    throw new Error(`Unexpected import: ${name}`);
  };
  new Script(`(function(require, module, exports) { ${code}\n })`).runInThisContext()(
    requireMock,
    module,
    module.exports,
  );
  const api = module.exports;
  data = { id: 8, company_id: 2, contract_no: 'HT-1' };
  assert.equal(await api.createCompanyContract(2, {}), data);
  assert.equal(await api.updateCompanyContract(2, 8, {}), data);
  data = { message: '合同编号超过长度限制' };
  await assert.rejects(api.createCompanyContract(2, {}), /合同编号超过长度限制/);
  await assert.rejects(api.updateCompanyContract(2, 8, {}), /合同编号超过长度限制/);
  data = null;
  await assert.rejects(api.createCompanyContract(2, {}), /未返回有效/);
  data = { id: 8, company_id: 3 };
  await assert.rejects(api.updateCompanyContract(2, 8, {}), /未返回有效/);
  data = { id: 9, company_id: 2 };
  await assert.rejects(api.updateCompanyContract(2, 8, {}), /未返回有效/);
});
