import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { Script } from 'node:vm';
import ts from 'typescript';
import {
  listRuntimeUploadAllowedExtensions,
  resolveRuntimeAttachmentAllowedTypes,
  runtimeFilesToUploadFiles,
  validateRuntimeUploadBeforeAdd,
} from './utils/upload-file';
import type { RuntimeFileItem } from './types';

const nodeRequire = createRequire(import.meta.url);
const srcRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../../..');
const uploadedNames: string[] = [];
const warnings: string[] = [];

const vue = nodeRequire('vue') as typeof import('vue');
const { renderToString } = nodeRequire('vue/server-renderer') as {
  renderToString: (input: unknown) => Promise<string>;
};

function loadTs(absFile: string, cache = new Map<string, Record<string, unknown>>()) {
  const cached = cache.get(absFile);
  if (cached) return cached;
  const exportsObject: Record<string, unknown> = {};
  const module = { exports: exportsObject };
  cache.set(absFile, exportsObject);
  const code = ts.transpileModule(readFileSync(absFile, 'utf8'), {
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2022,
      esModuleInterop: true,
    },
    fileName: absFile,
  }).outputText;
  const dir = dirname(absFile);
  const localRequire = (request: string) => {
    if (request === '@/service/api/oss') {
      return {
        async uploadOssFile(file: File) {
          uploadedNames.push(file.name);
          return { id: uploadedNames.length };
        },
        async fetchOssFileAccessUrl() {
          return 'https://example.com/uploaded';
        },
      };
    }
    if (request === 'element-plus') {
      return {
        ElMessage: {
          warning(message: string) {
            warnings.push(message);
          },
          error() {},
        },
      };
    }
    if (request === 'vue') return vue;
    if (request.startsWith('.')) {
      const base = resolve(dir, request);
      return loadTs(base.endsWith('.ts') ? base : `${base}.ts`, cache);
    }
    if (request.startsWith('@/')) {
      const base = resolve(srcRoot, request.slice(2));
      return loadTs(base.endsWith('.ts') ? base : `${base}.ts`, cache);
    }
    return nodeRequire(request);
  };
  const runner = new Script(`(function(require, module, exports) { ${code}\n })`);
  runner.runInThisContext()(localRequire, module, exportsObject);
  return module.exports;
}

const uploadModule = loadTs(
  resolve(dirname(fileURLToPath(import.meta.url)), 'composables/use-runtime-file-upload.ts'),
) as {
  useRuntimeFileUpload(options: {
    model: { value: Array<Record<string, unknown>> | undefined };
    locked: { value: boolean };
    previewUrl?: boolean;
    bizTag: string;
    maxSizeMB?: { value: number };
    maxCount?: { value: number };
    allowedTypes?: { value: string };
  }): { onUploadChange: (files: Array<Record<string, unknown>>) => void };
};

function fileOf(name: string, size = 8): File {
  return new File([new Uint8Array(size)], name);
}

async function setupUpload(options?: { allowedTypes?: string; maxCount?: number }) {
  uploadedNames.length = 0;
  warnings.length = 0;
  const model = vue.ref<Array<Record<string, unknown>> | undefined>(undefined);
  const locked = vue.ref(false);
  const allowedTypes =
    options && 'allowedTypes' in options ? vue.ref(options.allowedTypes ?? '') : undefined;
  let onUploadChange!: (files: Array<Record<string, unknown>>) => void;
  await renderToString(
    vue.createSSRApp({
      setup() {
        const ctx = uploadModule.useRuntimeFileUpload({
          model,
          locked,
          previewUrl: false,
          bizTag: 'attachment',
          maxSizeMB: vue.ref(20),
          maxCount: vue.ref(options?.maxCount ?? 9),
          allowedTypes,
        });
        onUploadChange = ctx.onUploadChange;
        return () => vue.h('div');
      },
    }),
  );
  return {
    model,
    select(names: string[]) {
      const existing = runtimeFilesToUploadFiles(
        (Array.isArray(model.value) ? model.value : []) as RuntimeFileItem[],
      );
      const next: Array<Record<string, unknown>> = [...existing];
      for (const name of names) {
        const raw = fileOf(name);
        next.push({ name, size: raw.size, uid: next.length + 1, status: 'ready', raw });
      }
      onUploadChange(next);
    },
  };
}

test('attachment allowed types keep the existing empty and default rules', () => {
  assert.equal(resolveRuntimeAttachmentAllowedTypes(undefined), '.pdf,.doc,.docx,.xls,.xlsx,.zip');
  assert.equal(resolveRuntimeAttachmentAllowedTypes(''), '');
  assert.deepEqual(listRuntimeUploadAllowedExtensions(' .txt, .PDF ,, txt '), ['.txt', '.pdf']);
});

test('validator accepts txt, pdf and uppercase suffixes, and rejects csv without using a slot', () => {
  const limits = { currentCount: 0, maxCount: 1, maxSizeMB: 20, allowedTypes: '.txt,.pdf' };
  assert.equal(
    validateRuntimeUploadBeforeAdd({ ...limits, file: fileOf('notes.txt') }).allowed,
    true,
  );
  assert.equal(validateRuntimeUploadBeforeAdd({ ...limits, file: fileOf('a.PDF') }).allowed, true);
  assert.deepEqual(validateRuntimeUploadBeforeAdd({ ...limits, file: fileOf('data.CSV') }), {
    allowed: false,
    message: '仅支持 .txt、.pdf 格式',
  });
  assert.equal(
    validateRuntimeUploadBeforeAdd({
      ...limits,
      currentCount: 1,
      file: fileOf('notes.txt'),
    }).allowed,
    false,
  );
  assert.equal(
    validateRuntimeUploadBeforeAdd({
      file: fileOf('data.csv'),
      currentCount: 0,
      maxCount: 1,
      maxSizeMB: 20,
    }).allowed,
    true,
  );
  assert.equal(
    validateRuntimeUploadBeforeAdd({
      file: fileOf('data.csv'),
      currentCount: 0,
      maxCount: 1,
      maxSizeMB: 20,
      allowedTypes: '',
    }).allowed,
    true,
  );
});

test('txt, pdf and uppercase files upload, while csv never calls OSS', async () => {
  const harness = await setupUpload({ allowedTypes: '.txt, .pdf' });
  harness.select(['notes.txt', 'a.PDF', 'DATA.CSV']);
  assert.deepEqual(
    harness.model.value?.map((item) => item.name),
    ['notes.txt', 'a.PDF'],
  );
  assert.deepEqual(uploadedNames, ['notes.txt', 'a.PDF']);
  assert.deepEqual(warnings, ['「DATA.CSV」仅支持 .txt、.pdf 格式']);
});

test('an illegal file does not consume the remaining upload slot', async () => {
  const harness = await setupUpload({ allowedTypes: '.txt,.pdf', maxCount: 1 });
  harness.model.value = [{ uid: 'kept', name: 'saved.pdf', size: 4, status: 'success' }];
  harness.select(['data.csv']);
  assert.deepEqual(
    harness.model.value?.map((item) => item.name),
    ['saved.pdf'],
  );
  assert.deepEqual(uploadedNames, []);

  const mixed = await setupUpload({ allowedTypes: '.txt,.pdf', maxCount: 1 });
  mixed.select(['data.csv', 'notes.txt', 'extra.pdf']);
  assert.deepEqual(
    mixed.model.value?.map((item) => item.name),
    ['notes.txt'],
  );
  assert.deepEqual(uploadedNames, ['notes.txt']);
});

test('callers that do not pass allowed types still upload csv', async () => {
  const harness = await setupUpload();
  harness.select(['data.csv']);
  assert.deepEqual(
    harness.model.value?.map((item) => item.name),
    ['data.csv'],
  );
  assert.deepEqual(uploadedNames, ['data.csv']);
  assert.deepEqual(warnings, []);
});
