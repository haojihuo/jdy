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
import * as contractMoney from './company-contract-money';
import * as uploadLimit from './company-contract-upload-limit';
import * as uploadSession from './company-contract-upload-session';

installTestDom();

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => {
    resolve = done;
  });
  return { promise, resolve };
}

test('??????????????????????????', async () => {
  const vue = await import('vue');
  const files: Array<ReturnType<typeof deferred<string>>> = [];
  const filename = fileURLToPath(new URL('./company-contract-form-panel.vue', import.meta.url));
  const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
  const script = compileScript(descriptor, { id: 'contract-form-panel-test' });
  const code = ts.transpileModule(script.content, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const module = { exports: {} as { default?: any } };
  const requireMock = (name: string) => {
    if (name === 'vue') return vue;
    if (name === 'element-plus') return { ElMessage: { error() {}, warning() {} } };
    if (name === '@element-plus/icons-vue') return {};
    if (name.endsWith('/platform-contract-validation')) return contractValidation;
    if (name.endsWith('/oss')) {
      return {
        fetchOssContractObjectUrl() {
          const request = deferred<string>();
          files.push(request);
          return request.promise;
        },
        uploadOssFile() {
          throw new Error('preview test must not upload');
        },
      };
    }
    if (name.endsWith('company-contract-upload-session')) return uploadSession;
    if (name.endsWith('company-contract-upload-limit')) return uploadLimit;
    if (name.endsWith('company-contract-money')) return contractMoney;
    throw new Error(`Unexpected import: ${name}`);
  };
  new Script(`(function(require, module, exports) { ${code}\n })`, { filename }).runInThisContext()(
    requireMock,
    module,
    module.exports,
  );
  const component = module.exports.default;
  component.render = () => null;
  const input = vue.reactive({
    mode: 'edit',
    modelValue: {
      id: 9,
      contract_file_id: 383,
      contract_file_url: null,
      payment_voucher_file_id: null,
      payment_voucher_url: null,
    },
  });
  const child = vue.ref<any>();
  const host = document.createElement('div');
  const app = vue.createApp({ render: () => vue.h(component, { ...input, ref: child }) });
  app.mount(host);
  const state = () => child.value.$.setupState;
  const flush = async () => {
    await setImmediate();
    await vue.nextTick();
  };
  const revoked: string[] = [];
  const original = URL.revokeObjectURL;
  URL.revokeObjectURL = (url) => {
    revoked.push(url);
    original(url);
  };
  try {
    await flush();
    assert.equal(files.length, 0, '???????????');
    const pending = state().previewAttachment('contract_file_url');
    await flush();
    assert.equal(files.length, 1, '???????????');
    app.unmount();
    const staleUrl = URL.createObjectURL(new Blob(['stale']));
    files[0].resolve(`${staleUrl}#attachment.pdf`);
    await pending;
    assert.ok(revoked.includes(staleUrl), '??????????????');
  } finally {
    URL.revokeObjectURL = original;
  }
});
