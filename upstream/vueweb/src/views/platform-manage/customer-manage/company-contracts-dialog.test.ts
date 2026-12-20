import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { Script } from 'node:vm';
import { setImmediate } from 'node:timers/promises';
import { compileScript, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import { installTestDom } from '../../../hooks/common/test-dom';
import * as contractValidation from '../../../service/api/platform-contract-validation';
import * as uploadSession from './company-contract-upload-session';

installTestDom();

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => {
    resolve = done;
  });
  return { promise, resolve };
}

test('实际合同弹窗丢弃旧客户、关闭及卸载后到达的列表和附件响应', async () => {
  const vue = await import('vue');
  const lists: Array<{ companyId: number; request: ReturnType<typeof deferred<any>> }> = [];
  const files: Array<ReturnType<typeof deferred<string>>> = [];
  const messages: string[] = [];
  const warnings: string[] = [];
  let saveCalls = 0;
  const filename = fileURLToPath(new URL('./company-contracts-dialog.vue', import.meta.url));
  const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
  const script = compileScript(descriptor, { id: 'contract-dialog-test' });
  const code = ts.transpileModule(script.content, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const module = { exports: {} as any };
  const api = {
    async createCompanyContract() {
      saveCalls += 1;
      throw new Error('save rejected');
    },
    async updateCompanyContract() {
      saveCalls += 1;
      throw new Error('save rejected');
    },
    fetchCompanyContractList(companyId: number) {
      const request = deferred<any>();
      lists.push({ companyId, request });
      return request.promise;
    },
    extractPlatformContractErrorMessage: String,
  };
  const requireMock = (name: string) => {
    if (name === 'vue') return vue;
    if (name === 'element-plus')
      return {
        ElMessage: {
          error: (message: string) => messages.push(message),
          warning: (message: string) => warnings.push(message),
        },
      };
    if (name.endsWith('/platform-contract-validation')) return contractValidation;
    if (name.endsWith('/platform-contracts')) return api;
    if (name.endsWith('/oss'))
      return {
        fetchOssContractObjectUrl() {
          const request = deferred<string>();
          files.push(request);
          return request.promise;
        },
      };
    if (name.endsWith('company-contract-upload-session')) return uploadSession;
    if (name.endsWith('company-contract-money'))
      return { firstNegativeContractMoneyMessage: () => null };
    if (name.endsWith('.vue')) return { default: {} };
    throw new Error(`Unexpected import: ${name}`);
  };
  new Script(`(function(require, module, exports) { ${code}\n })`, { filename }).runInThisContext()(
    requireMock,
    module,
    module.exports,
  );
  const component = module.exports.default;
  component.render = () => null;
  const input = vue.reactive({ modelValue: false, item: { company_id: 1, charge_mode: 'paid' } });
  const child = vue.ref<any>();
  const host = document.createElement('div');
  const app = vue.createApp({ render: () => vue.h(component, { ...input, ref: child }) });
  app.mount(host);
  const state = () => child.value.$.setupState;
  const flush = async () => {
    await setImmediate();
    await vue.nextTick();
  };
  const row = (id: number, attachment = false) => ({
    id,
    contract_no: `HT-${id}`,
    contract_file_id: attachment ? id : null,
  });
  try {
    input.modelValue = true;
    await flush();
    assert.equal(lists[0].companyId, 1);
    input.item = { company_id: 2, charge_mode: 'paid' };
    await flush();
    assert.equal(lists[1].companyId, 2, '加载期间切换客户仍必须发起新请求');
    lists[1].request.resolve({ items: [row(2, true)], total: 1 });
    await flush();
    lists[0].request.resolve({ items: [row(1, true)], total: 1 });
    await flush();
    assert.equal(state().rows[0].id, 2);
    assert.equal(files.length, 0, '列表加载不读取附件，过期列表也不读取');

    const assertLongNumberBlocked = async (mode: string) => {
      state().openForm(mode, state().rows[0]);
      state().formModel.contract_no = 'A'.repeat(65);
      await state().handleSave();
      assert.equal(saveCalls, 0, '新增和编辑超长编号均不得调用接口');
    };
    await assertLongNumberBlocked('add');
    await assertLongNumberBlocked('edit');
    assert.equal(warnings.length, 2);
    state().formModel.contract_no = 'A'.repeat(64);
    await state().handleSave();
    assert.equal(saveCalls, 1, '64 字符的编号允许提交');
    assert.equal(state().panel, 'form', '保存失败保留编辑页');
    assert.equal(messages.length, 1);
    messages.length = 0;
    state().backToList();

    state().handleView({ ...row(4, true), contract_file_url: null });
    await flush();
    assert.equal(state().panel, 'form', '查看直接打开表单');
    assert.equal(files.length, 0, '查看不下载附件');
    state().backToList();
    state().handleEdit({ ...row(3, true), contract_file_url: null });
    await flush();
    assert.equal(state().panel, 'form', '编辑直接打开表单');
    assert.equal(files.length, 0, '编辑不下载附件');
    input.modelValue = false;
    await flush();
    assert.deepEqual(state().rows, []);
  } finally {
    app.unmount();
  }
});
