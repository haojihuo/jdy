import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { Script } from 'node:vm';
import ts from 'typescript';
import type { FieldSchema } from '../types/schema';

const nodeRequire = createRequire(import.meta.url);
const srcRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

const displayItems: Array<{
  field_id: string;
  code: string;
  label: string;
  type: string;
  selectable: boolean;
  display_path: string;
  subform_field_id?: string;
}> = [
  {
    field_id: 'source_text',
    code: 'text',
    label: '单行文本',
    type: 'input_text',
    selectable: true,
    display_path: '单行文本',
  },
  {
    field_id: 'source_num',
    code: 'num',
    label: '数字',
    type: 'number',
    selectable: true,
    display_path: '数字',
  },
];

type PageResult = {
  items: Array<Record<string, unknown>>;
  total: number;
  pagination?: { total: number; last_page: number };
};

let pageImpl: () => Promise<PageResult> = async () => ({ items: [], total: 0 });
let queryImpl: () => Promise<{ items: Array<Record<string, unknown>> }> = async () => ({
  items: [],
});

const apiMock = {
  async getFormDesignerDisplayFields() {
    return { definition_id: 10, items: displayItems.map((item) => ({ ...item })) };
  },
  getFormInstancePage() {
    return pageImpl();
  },
  queryFormInstances() {
    return queryImpl();
  },
  async getFormInstanceDetail() {
    return {
      index_id: 1,
      mongo_instance_id: 'mongo_num',
      definition_id: 10,
      status: 'active',
      created_by: 'u1',
      created_at: '2026-01-01',
      updated_at: '2026-01-01',
      root_values: {},
      subform_values: {},
    };
  },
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
    if (request === '@/service/api/form-designer') return apiMock;
    if (request === './default-value-formula-runtime') {
      return { applyDefaultFormulasToDialogModel: async () => {} };
    }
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

const utilityCache = new Map<string, Record<string, unknown>>();
const runtime = loadTs(
  resolve(dirname(fileURLToPath(import.meta.url)), 'default-value-runtime-utils.ts'),
  utilityCache,
) as {
  applyDefaultLinkagesToRuntimeModel(
    fields: FieldSchema[],
    model: Record<string, unknown>,
    options?: {
      changedTargets?: ReadonlySet<string>;
      getCurrentModel?: () => Record<string, unknown> | undefined;
    },
  ): Promise<void>;
  applyDefaultLinkagesToDialogModel(input: {
    dialogFields: Array<Record<string, unknown>>;
    model: Record<string, unknown>;
  }): Promise<void>;
};
const { preserveSubformRowId } = loadTs(
  resolve(dirname(fileURLToPath(import.meta.url)), 'subform-row-identity.ts'),
  utilityCache,
) as typeof import('./subform-row-identity');

function record(text: string, num: unknown): Record<string, unknown> {
  return {
    index_id: 1,
    mongo_instance_id: 'mongo_num',
    definition_id: 10,
    status: 'active',
    created_by: 'u1',
    created_at: '2026-01-01',
    updated_at: '2026-01-01',
    root_values: { text, num },
  };
}

function usePage(text: string, num: unknown): void {
  pageImpl = async () => ({ items: [record(text, num)], total: 1 });
}

function textField(): FieldSchema {
  return {
    id: 'field_text',
    label: '单行文本01',
    type: 'input_text',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
  };
}

function numberField(): FieldSchema {
  return {
    id: 'field_num',
    label: '数字01',
    type: 'number',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      defaultMode: 'linkage',
      defaultLinkage: {
        sourceFormName: '源表',
        sourceSystemId: 1,
        sourceColumnId: 2,
        sourceDefinitionId: 10,
        filterMatchMode: 'all',
        filters: [
          {
            id: 'f1',
            sourceFieldId: 'source_text',
            sourceDisplayPath: '单行文本',
            operator: 'eq',
            valueType: 'form_field',
            targetFieldId: 'field_text',
            targetFieldLabel: '单行文本01',
            staticValue: '',
          },
        ],
        sourceFieldId: 'source_num',
        sourceDisplayPath: '数字',
      },
    },
    children: [],
  };
}

test('successful queries clear, restore, and keep zero or empty source values', async () => {
  const fields = [textField(), numberField()];
  const other: FieldSchema = { ...textField(), id: 'field_other', label: '其他' };
  const model: Record<string, unknown> = {
    field_text: 'duohangwenben',
    field_num: '',
    field_other: '保留',
  };

  usePage('duohangwenben', 1102);
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, 1102);
  assert.equal(model.field_other, '保留');

  model.field_text = 'duohangwenben22';
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, '');
  assert.equal(model.field_other, '保留');

  model.field_text = 'duohangwenben';
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, 1102);

  usePage('duohangwenben', null);
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, '');

  usePage('duohangwenben', 0);
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, 0);
});

test('invalid config, a missing source field, and a failed request do not clear', async () => {
  const invalid = numberField();
  invalid.specialSettings = {
    defaultMode: 'linkage',
    defaultLinkage: {
      sourceSystemId: 0,
      sourceColumnId: 0,
      sourceFieldId: '',
      sourceDisplayPath: '',
      filters: [],
    },
  };
  const invalidModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), invalid], invalidModel);
  assert.equal(invalidModel.field_num, 1102);

  const savedNum = displayItems.find((item) => item.field_id === 'source_num');
  const numIndex = displayItems.findIndex((item) => item.field_id === 'source_num');
  displayItems.splice(numIndex, 1);
  const missingModel: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
  try {
    await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], missingModel);
    assert.equal(missingModel.field_num, 1102);
  } finally {
    if (savedNum) displayItems.splice(numIndex, 0, savedNum);
  }

  pageImpl = async () => {
    throw new Error('network');
  };
  const failedModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await assert.rejects(
    runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], failedModel),
    /network/,
  );
  assert.equal(failedModel.field_num, 1102);
});

test('refreshing one linkage does not clear another unmatched linkage', async () => {
  const other = { ...numberField(), id: 'field_other_num' };
  usePage('different record', 7);
  const model = { field_text: 'no match', field_num: 1102, field_other_num: 888 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField(), other], model, {
    changedTargets: new Set(['["root","field_num"]']),
  });
  assert.equal(model.field_num, '');
  assert.equal(model.field_other_num, 888);
});

test('an incomplete candidate page asks the server and preserves the value only on failure', async (t) => {
  t.after(() => {
    queryImpl = async () => ({ items: [] });
  });
  queryImpl = async () => {
    throw new Error('query failed');
  };
  const fields = [textField(), numberField()];
  const model = { field_text: 'older record', field_num: 1102 };
  pageImpl = async () => ({
    items: [record('newer record', 7)],
    total: 101,
    pagination: { total: 101, last_page: 2 },
  });

  await assert.rejects(runtime.applyDefaultLinkagesToRuntimeModel(fields, model), /query failed/);
  assert.equal(model.field_num, 1102);

  queryImpl = async () => ({ items: [record('older record', 55)] });
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, 55);

  model.field_text = 'newer record';
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, 7);
});

test('rows beyond the subform detail limit are looked up on the server', async (t) => {
  queryImpl = async () => ({
    items: [{ root_values: {}, subform_values: { source_subform: [{ num: 66 }] } }],
  });
  const sourceNumber = displayItems.find((item) => item.field_id === 'source_num');
  assert.ok(sourceNumber);
  sourceNumber.subform_field_id = 'source_subform';
  t.after(() => {
    delete sourceNumber.subform_field_id;
    queryImpl = async () => ({ items: [] });
  });
  pageImpl = async () => ({
    items: Array.from({ length: 31 }, () => record('other', 0)),
    total: 31,
    pagination: { total: 31, last_page: 1 },
  });
  const model = { field_text: 'older record', field_num: 1102 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], model);
  assert.equal(model.field_num, 66);
});

test('a failed source subform detail request preserves the previous value', async (t) => {
  const sourceNumber = displayItems.find((item) => item.field_id === 'source_num');
  assert.ok(sourceNumber);
  sourceNumber.subform_field_id = 'source_subform';
  t.after(() => {
    delete sourceNumber.subform_field_id;
  });
  t.mock.method(apiMock, 'getFormInstanceDetail', async () => {
    throw new Error('detail request failed');
  });

  usePage('duohangwenben', 1102);
  const model = { field_text: 'duohangwenben', field_num: 1102 };
  await assert.rejects(
    runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], model),
    /detail request failed/,
  );
  assert.equal(model.field_num, 1102);
});

test('tabs, subform rows, and the dialog entry clear only the unmatched target', async () => {
  usePage('duohangwenben', 1102);
  const tabs: FieldSchema = {
    ...textField(),
    id: 'field_tabs',
    label: '标签页',
    type: 'tabs',
    children: [textField(), numberField()],
  };
  const tabModel: Record<string, unknown> = {
    field_text: 'duohangwenben22',
    field_num: 1102,
    field_outside: '不动',
  };
  await runtime.applyDefaultLinkagesToRuntimeModel([tabs], tabModel);
  assert.equal(tabModel.field_num, '');
  assert.equal(tabModel.field_outside, '不动');

  const subform: FieldSchema = {
    ...textField(),
    id: 'field_subform',
    label: '子表',
    type: 'subform',
    children: [textField(), numberField()],
  };
  const rows = [
    { field_text: 'duohangwenben', field_num: '', field_note: '第一行' },
    { field_text: 'duohangwenben22', field_num: 1102, field_note: '第二行' },
  ];
  await runtime.applyDefaultLinkagesToRuntimeModel([subform], { field_subform: rows });
  assert.equal(rows[0]?.field_num, 1102);
  assert.equal(rows[0]?.field_note, '第一行');
  assert.equal(rows[1]?.field_num, '');
  assert.equal(rows[1]?.field_text, 'duohangwenben22');
  assert.equal(rows[1]?.field_note, '第二行');

  const dialogModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await runtime.applyDefaultLinkagesToDialogModel({
    dialogFields: [
      { key: 'field_text', schemaFieldId: 'field_text', type: 'input_text', specialSettings: {} },
      {
        key: 'field_num',
        schemaFieldId: 'field_num',
        type: 'number',
        specialSettings: numberField().specialSettings,
      },
    ],
    model: dialogModel,
  });
  assert.equal(dialogModel.field_num, '');
  assert.equal(dialogModel.field_text, 'duohangwenben22');
});

test('an older request does not overwrite a newer no-match clear', async () => {
  const fields = [textField(), numberField()];
  const model: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
  let pageCalls = 0;
  let resolveSlow: ((value: PageResult) => void) | undefined;
  pageImpl = () => {
    pageCalls += 1;
    if (pageCalls === 1) {
      return new Promise<PageResult>((finish) => {
        resolveSlow = finish;
      });
    }
    return Promise.resolve({ items: [record('duohangwenben', 1102)], total: 1 });
  };

  const slow = runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  await new Promise((done) => {
    setImmediate(done);
  });
  assert.equal(pageCalls, 1);
  model.field_text = 'duohangwenben22';
  const latest = runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  await latest;
  assert.equal(model.field_num, '');
  resolveSlow?.({ items: [record('duohangwenben', 9999)], total: 1 });
  await slow;
  assert.equal(model.field_num, '');
});

test('pending linkage writes to the replacement model when its filters still match', async () => {
  const fields = [textField(), numberField()];
  const original = { field_text: 'no match', field_num: 1102 };
  let current = { ...original, note: '' };
  let finish!: (result: PageResult) => void;
  pageImpl = () =>
    new Promise<PageResult>((done) => {
      finish = done;
    });
  const refresh = runtime.applyDefaultLinkagesToRuntimeModel(fields, current, {
    getCurrentModel: () => current,
  });
  await new Promise((done) => {
    setImmediate(done);
  });
  const previous = current;
  current = { ...previous, note: 'kept' };
  finish({ items: [], total: 0 });
  await refresh;
  assert.deepEqual(current, { field_text: 'no match', field_num: '', note: 'kept' });
  assert.equal(previous.field_num, 1102);
});

test('pending subform linkage follows the same row after deletion and an unrelated edit', async () => {
  const subform: FieldSchema = {
    ...textField(),
    id: 'rows',
    type: 'subform',
    children: [textField(), numberField()],
  };
  const removed = { field_text: 'no match', field_num: 77, note: '' };
  const remaining = { field_text: 'no match', field_num: 1102, note: '' };
  let current = { rows: [removed, remaining] };
  let finish!: (result: PageResult) => void;
  pageImpl = () =>
    new Promise<PageResult>((done) => {
      finish = done;
    });
  const refresh = runtime.applyDefaultLinkagesToRuntimeModel([subform], current, {
    getCurrentModel: () => current,
  });
  await new Promise((done) => {
    setImmediate(done);
  });
  const edited = preserveSubformRowId(remaining, { ...remaining, note: 'kept' });
  current = { rows: [edited] };
  finish({ items: [], total: 0 });
  await refresh;
  assert.deepEqual(current.rows, [{ field_text: 'no match', field_num: '', note: 'kept' }]);
  assert.equal(removed.field_num, 77);
  assert.equal(remaining.field_num, 1102);
});
