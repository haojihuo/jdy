import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { Script } from 'node:vm';
import ts from 'typescript';
import * as formulaAtoms from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../../types/schema';
import {
  applyDefaultFormulasToRuntimeModel,
  applyDefaultFormulasToSubformRows,
} from '../../utils/default-value-formula-runtime';
import { isNewSubformRow, markNewSubformRow } from '../../utils/subform-row-identity';
import { addSubformRowToModel } from './utils/subform';

function loadUtility(filename: string, dependencies: Record<string, unknown>) {
  const code = ts.transpileModule(readFileSync(new URL(filename, import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const module = { exports: {} as Record<string, any> };
  new Script(`(function(require, module, exports) { ${code}\n })`).runInThisContext()(
    (name: string) => {
      assert.ok(name in dependencies, `Unexpected dependency ${name}`);
      return dependencies[name];
    },
    module,
    module.exports,
  );
  return module.exports;
}

const relationAttributeUtils = loadUtility('../../utils/relation-attribute-utils.ts', {});
const defaultUtils = loadUtility('../../utils/default-value-utils.ts', {
  '@/features/formula-editor/utils/formula-atoms': formulaAtoms,
  './date-display': {},
  './relation-attribute-utils': relationAttributeUtils,
});
const runtimeUtils = loadUtility('../../utils/default-value-runtime-utils.ts', {
  '@/service/api/form-designer': {},
  './default-value-formula-runtime': {},
  './default-value-utils': defaultUtils,
  './select-data-runtime-utils': {},
  './subform-row-identity': loadUtility('../../utils/subform-row-identity.ts', {
    vue: { toRaw: (row: object) => row },
  }),
});
const linkageField = {
  id: 'subsidy',
  type: 'number',
  specialSettings: {
    defaultMode: 'linkage',
    defaultLinkage: {
      sourceSystemId: 7,
      sourceColumnId: 2,
      sourceFieldId: 'field_4',
      filters: [
        {
          sourceFieldId: 'field_1',
          operator: 'eq',
          valueType: 'form_field',
          targetFieldId: 'query',
        },
      ],
    },
  },
} as FieldSchema;

// Execute the actual SFC initialization/refresh functions with bounded service doubles.
const source = readFileSync(new URL('./form-runtime.vue', import.meta.url), 'utf8');
function functionSource(name: string): string {
  const start = source.indexOf(`async function ${name}(`);
  return source.slice(start, source.indexOf('\n}\n', start) + 3);
}

function harness(mode: string, saved: unknown, linked: number) {
  const model: Record<string, unknown> = { query: 'PAY', subsidy: saved };
  let requests = 0;
  let customInitializations = 0;
  let formulaInitializations = 0;
  let formulaNotifications = 0;
  let scheduledRefreshes = 0;
  let onRequest = async () => {};
  let refreshedTargets: ReadonlySet<string> | undefined;
  const utils = {
    applyDefaultFormulasToSubformRows,
    applyCustomDefaultsToModel(
      ...args: Parameters<typeof runtimeUtils.applyCustomDefaultsToModel>
    ) {
      customInitializations += 1;
      runtimeUtils.applyCustomDefaultsToModel(...args);
    },
    applyDefaultFormulasToRuntimeModel(
      ...args: Parameters<typeof applyDefaultFormulasToRuntimeModel>
    ) {
      formulaInitializations += 1;
      applyDefaultFormulasToRuntimeModel(...args);
    },
    async applyDefaultLinkagesToRuntimeModel(
      _fields: FieldSchema[],
      _model: Record<string, unknown>,
      options?: { changedTargets?: ReadonlySet<string> },
    ) {
      requests += 1;
      refreshedTargets = options?.changedTargets;
      await onRequest();
      model.subsidy = linked;
    },
  };
  const context = {
    isNewSubformRow,
    props: { mode },
    runtimeModel: { value: model },
    runtimeFields: { value: [linkageField] },
    linkageDefaultsInitializing: { value: true },
    notifyIncompleteDefaultFormulas() {
      formulaNotifications += 1;
    },
    scheduleRuntimeLinkageDefaults() {
      assert.equal(context.linkageDefaultsInitializing.value, false);
      scheduledRefreshes += 1;
    },
    buildRuntimeLinkageDependencySignatures: runtimeUtils.buildRuntimeLinkageDependencySignatures,
    serviceDouble: utils,
  };
  const code = ts.transpileModule(
    `let lastLinkageSignatures = new Map();
    let linkageInitVersion = 0;
    let linkageRefreshRunning = false;
    let linkageRefreshQueued = false;
    ${functionSource('initRuntimeDefaults')}
    ${functionSource('applyRuntimeFormulaAndLinkageDefaults')}
    ${functionSource('runRuntimeRefresh')}
    globalThis.api = { initRuntimeDefaults, applyRuntimeFormulaAndLinkageDefaults, runRuntimeRefresh };`.replace(
      /await import\([\s\S]*?\)/g,
      'serviceDouble',
    ),
    { compilerOptions: { target: ts.ScriptTarget.ES2022 } },
  ).outputText;
  const sandbox = { ...context, api: undefined as unknown };
  new Script(code).runInNewContext(sandbox);
  return {
    ...context,
    api: sandbox.api as {
      initRuntimeDefaults(): Promise<void>;
      applyRuntimeFormulaAndLinkageDefaults(): Promise<void>;
      runRuntimeRefresh(): Promise<void>;
    },
    requests: () => requests,
    scheduledRefreshes: () => scheduledRefreshes,
    refreshedTargets: () => refreshedTargets,
    setOnRequest(callback: () => Promise<void>) {
      onRequest = callback;
    },
    initializationCounts: () => [
      customInitializations,
      formulaInitializations,
      formulaNotifications,
    ],
  };
}

for (const mode of ['create', 'preview']) {
  test(`${mode} refreshes filters changed during the first linkage request`, async () => {
    const h = harness(mode, undefined, 1102);
    const queried: unknown[] = [];
    let finishInitialRequest!: () => void;
    let signalStarted!: () => void;
    const started = new Promise<void>((resolve) => {
      signalStarted = resolve;
    });
    h.setOnRequest(() => {
      queried.push(h.runtimeModel.value.query);
      if (queried.length > 1) return Promise.resolve();
      return new Promise<void>((resolve) => {
        finishInitialRequest = resolve;
        signalStarted();
      });
    });

    const initializing = h.api.initRuntimeDefaults();
    await started;
    h.runtimeModel.value.query = 'LATEST';
    assert.equal(h.scheduledRefreshes(), 0);
    finishInitialRequest();
    await initializing;
    assert.equal(h.scheduledRefreshes(), 1);
    await h.api.runRuntimeRefresh();
    assert.deepEqual(queried, ['PAY', 'LATEST']);
  });
}

test('refresh selects only the linkage with changed dependencies', async () => {
  const h = harness('edit', 1102, 9);
  const other = structuredClone(linkageField);
  other.id = 'other';
  other.specialSettings.defaultLinkage = {
    ...(other.specialSettings.defaultLinkage as Record<string, unknown>),
    filters: [],
  };
  h.runtimeFields.value.push(other);
  h.runtimeModel.value.other = 888;
  await h.api.initRuntimeDefaults();

  h.runtimeModel.value.query = 'OTHER';
  await h.api.runRuntimeRefresh();
  assert.deepEqual(Array.from(h.refreshedTargets() ?? []), ['["root","subsidy"]']);
  assert.equal(h.runtimeModel.value.other, 888);
});

test('a failed refresh still drains the latest queued change', async () => {
  const h = harness('edit', 1102, 9);
  await h.api.initRuntimeDefaults();
  let failRequest!: (error: Error) => void;
  let signalStarted!: () => void;
  const started = new Promise<void>((resolve) => {
    signalStarted = resolve;
  });
  h.setOnRequest(() => {
    if (h.requests() > 1) return Promise.resolve();
    return new Promise<void>((_resolve, reject) => {
      failRequest = reject;
      signalStarted();
    });
  });

  h.runtimeModel.value.query = 'OLDER';
  const refreshing = h.api.runRuntimeRefresh();
  await started;
  h.runtimeModel.value.query = 'LATEST';
  await h.api.runRuntimeRefresh();
  failRequest(new Error('old request failed'));
  await refreshing;
  assert.equal(h.requests(), 2);
  assert.equal(h.runtimeModel.value.subsidy, 9);
});

for (const [saved, linked] of [
  [17.25, 0],
  [27.75, 0.2],
  [0, 50.5],
  [null, 0.2],
]) {
  test(`edit preserves saved ${saved} against source ${linked}, including unrelated saves`, async () => {
    const h = harness('edit', saved, linked as number);
    await h.api.initRuntimeDefaults();
    assert.equal(h.runtimeModel.value.subsidy, saved);
    assert.deepEqual(h.initializationCounts(), [1, 0, 0]);
    assert.equal(h.linkageDefaultsInitializing.value, false);
    h.runtimeModel.value.note = 'unrelated note only';
    await h.api.applyRuntimeFormulaAndLinkageDefaults();
    assert.equal(h.runtimeModel.value.subsidy, saved);
    assert.equal(h.requests(), 0);
    // Actual dependency changes must retain the existing linkage behavior.
    h.runtimeModel.value.query = 'OTHER';
    await h.api.applyRuntimeFormulaAndLinkageDefaults();
    assert.equal(h.runtimeModel.value.subsidy, linked);
    assert.equal(h.requests(), 1);
  });
}

for (const mode of ['create', 'preview']) {
  test(`${mode} still initializes linkage defaults`, async () => {
    const h = harness(mode, undefined, 0.2);
    await h.api.initRuntimeDefaults();
    assert.equal(h.runtimeModel.value.subsidy, 0.2);
    assert.equal(h.requests(), 1);
    assert.equal(h.scheduledRefreshes(), 0);
  });
}

test('view does not fetch linkage defaults', async () => {
  const h = harness('view', 27.75, 0.2);
  await h.api.initRuntimeDefaults();
  assert.equal(h.runtimeModel.value.subsidy, 27.75);
  assert.equal(h.requests(), 0);
});

test('edit preserves linkage inside tabs without refreshing on a note change', async () => {
  const h = harness('edit', 17.25, 0);
  h.runtimeFields.value = [{ id: 'tabs', type: 'tabs', children: [linkageField] } as FieldSchema];
  await h.api.initRuntimeDefaults();
  h.runtimeModel.value.note = 'changed';
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 0);
  assert.equal(h.runtimeModel.value.subsidy, 17.25);
});

test('edit preserves existing subform rows and still detects a row dependency change', async () => {
  const h = harness('edit', 17.25, 0);
  h.runtimeFields.value = [
    { id: 'rows', type: 'subform', children: [linkageField] } as FieldSchema,
  ];
  const rows = [
    { query: 'PAY', subsidy: 27.75 },
    { query: 'OTHER', subsidy: 0 },
  ];
  h.runtimeModel.value.rows = rows;
  await h.api.initRuntimeDefaults();
  h.runtimeModel.value.note = 'changed';
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 0);
  assert.deepEqual(
    rows.map((row) => row.subsidy),
    [27.75, 0],
  );
  h.runtimeModel.value.rows = [rows[1]];
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 0);
  rows[1].query = 'CHANGED';
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 1);
});

test('edit with constant linkage filters does not fetch on unrelated changes', async () => {
  const h = harness('edit', 17.25, 0);
  const field = structuredClone(linkageField);
  (field.specialSettings.defaultLinkage as { filters: unknown[] }).filters = [];
  h.runtimeFields.value = [field];
  await h.api.initRuntimeDefaults();
  h.runtimeModel.value.note = 'changed';
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 0);
  assert.equal(h.runtimeModel.value.subsidy, 17.25);
});

test('editing a saved nonempty manual value does not immediately reset it', async () => {
  const h = harness('edit', 17.25, 0);
  await h.api.initRuntimeDefaults();
  h.runtimeModel.value.subsidy = 35.5;
  await h.api.applyRuntimeFormulaAndLinkageDefaults();
  assert.equal(h.requests(), 0);
  assert.equal(h.runtimeModel.value.subsidy, 35.5);
});

for (const mode of ['create', 'edit']) {
  test(`${mode} applies the record's default formula policy when payroll inputs change`, async () => {
    const h = harness(mode, undefined, 0);
    h.runtimeFields.value = [
      { id: 'pay', label: '基本工资', type: 'number', specialSettings: {} },
      { id: 'deduction', label: '扣款', type: 'number', specialSettings: {} },
      {
        id: 'net',
        label: '实发',
        type: 'number',
        readonly: true,
        specialSettings: { defaultMode: 'formula', defaultFormulaText: '[基本工资]-[扣款]' },
      },
      {
        id: 'ratio',
        label: '扣款比值',
        type: 'number',
        readonly: true,
        specialSettings: {
          defaultMode: 'formula',
          defaultFormulaText: 'IF([扣款]==0,0,[基本工资]/[扣款])',
        },
      },
      {
        id: 'empty',
        label: '历史空值',
        type: 'number',
        readonly: true,
        specialSettings: { defaultMode: 'formula', defaultFormulaText: '[基本工资]' },
      },
    ] as FieldSchema[];
    const model = h.runtimeModel.value;
    Object.assign(model, { pay: -10, deduction: 2 });
    if (mode === 'edit') Object.assign(model, { net: -12, ratio: -5, empty: null });

    await h.api.initRuntimeDefaults();
    assert.deepEqual(
      [model.net, model.ratio, model.empty],
      [-12, -5, mode === 'edit' ? null : -10],
    );
    const checkPayroll = async (deduction: number, expected: readonly [number, number]) => {
      model.deduction = deduction;
      await h.api.runRuntimeRefresh();
      assert.deepEqual([model.net, model.ratio], mode === 'edit' ? [-12, -5] : expected);
      assert.equal(model.deduction, deduction);
    };
    await checkPayroll(0, [-10, 0]);
    await checkPayroll(4, [-14, -2.5]);
    assert.equal(model.empty, mode === 'edit' ? null : -10);
  });
}

test('edit keeps saved formula blanks and still calculates a row added in this session', async () => {
  const h = harness('edit', undefined, 0);
  const qty = { id: 'qty', label: '数量', type: 'number', specialSettings: {} } as FieldSchema;
  const price = { id: 'price', label: '单价', type: 'number', specialSettings: {} } as FieldSchema;
  const amount = {
    id: 'amount',
    label: '金额',
    type: 'number',
    specialSettings: { defaultMode: 'formula', defaultFormulaText: '[数量]*[单价]' },
  } as FieldSchema;
  const rowsField = {
    id: 'rows',
    label: '明细',
    type: 'subform',
    children: [qty, price, amount],
  } as FieldSchema;
  h.runtimeFields.value = [
    { id: 'pay', label: '基本工资', type: 'number', specialSettings: {} },
    {
      id: 'net',
      label: '实发',
      type: 'number',
      specialSettings: { defaultMode: 'formula', defaultFormulaText: '[基本工资]' },
    },
    {
      id: 'blank',
      label: '历史空值',
      type: 'number',
      specialSettings: { defaultMode: 'formula', defaultFormulaText: '[基本工资]' },
    },
    rowsField,
  ] as FieldSchema[];

  const saved = { qty: 2, price: 5, amount: 99 };
  const blankRow = { qty: 2, price: 5, amount: '' };
  const model = h.runtimeModel.value;
  Object.assign(model, { pay: 10, net: -12, blank: null, rows: [saved, blankRow] });

  await h.api.initRuntimeDefaults();
  assert.equal(model.net, -12);
  assert.equal(model.blank, null);
  assert.equal(saved.amount, 99);
  assert.equal(blankRow.amount, '');

  const added = addSubformRowToModel(rowsField, []).at(-1) as Record<string, unknown>;
  added.qty = 3;
  added.price = 4;
  model.rows = [saved, blankRow, added];
  model.pay = 20;
  saved.qty = 8;
  await h.api.runRuntimeRefresh();

  assert.equal(model.net, -12);
  assert.equal(model.blank, null);
  assert.equal(saved.amount, 99);
  assert.equal(blankRow.amount, '');
  assert.equal(added.amount, 12);
  assert.equal(isNewSubformRow(saved), false);
  assert.equal(isNewSubformRow(blankRow), false);
  assert.equal(isNewSubformRow(added), true);
});

function customDate(id: string): FieldSchema {
  return {
    id,
    type: 'date_time',
    specialSettings: { defaultMode: 'custom', defaultValue: '2028-02-29' },
  } as FieldSchema;
}

function customMulti(id: string): FieldSchema {
  return {
    id,
    type: 'multi_select',
    specialSettings: {
      defaultMode: 'custom',
      defaultValue: ['现场-0948'],
      options: [
        { label: '现场-0948', value: '现场-0948' },
        { label: '已保存', value: '已保存' },
      ],
    },
  } as FieldSchema;
}

function customNumber(id: string): FieldSchema {
  return {
    id,
    type: 'number',
    specialSettings: { defaultMode: 'custom', defaultValue: 9 },
  } as FieldSchema;
}

for (const mode of ['create', 'preview']) {
  test(`${mode} applies a fixed date and multi-select default without replacing 0`, async () => {
    const h = harness(mode, undefined, 0);
    h.runtimeFields.value = [
      customDate('field_3'),
      customMulti('field_23'),
      customNumber('qty'),
      { id: 'tabs', type: 'tabs', children: [customDate('tab_date')] } as FieldSchema,
    ];
    Object.assign(h.runtimeModel.value, {
      field_3: null,
      field_23: [],
      qty: 0,
      tab_date: '',
    });

    await h.api.initRuntimeDefaults();
    const model = h.runtimeModel.value;
    assert.equal(model.field_3, '2028-02-29');
    assert.deepEqual(model.field_23, ['现场-0948']);
    assert.equal(model.tab_date, '2028-02-29');
    assert.equal(model.qty, 0);
  });
}

test('edit keeps a cleared date and empty multi-select, including on an existing subform row', async () => {
  const h = harness('edit', undefined, 0);
  const rowsField = {
    id: 'rows',
    type: 'subform',
    children: [
      customDate('col_date'),
      customMulti('col_tags'),
      customNumber('col_qty'),
      customDate('col_kept'),
    ],
  } as FieldSchema;
  h.runtimeFields.value = [
    customDate('field_3'),
    customDate('field_3_null'),
    customMulti('field_23'),
    customMulti('field_23_blank'),
    customNumber('qty'),
    customDate('kept_date'),
    customMulti('kept_tags'),
    { id: 'tabs', type: 'tabs', children: [customDate('tab_date')] } as FieldSchema,
    rowsField,
  ];
  const savedRow = {
    col_date: '',
    col_tags: [] as string[],
    col_qty: 0,
    col_kept: '2026-05-01',
  };
  const sessionRow = markNewSubformRow({
    col_date: null,
    col_tags: [] as string[],
    col_qty: '',
    col_kept: '',
  });
  const model = h.runtimeModel.value;
  Object.assign(model, {
    field_3: '',
    field_3_null: null,
    field_23: [],
    field_23_blank: '',
    qty: 0,
    kept_date: '2026-05-01',
    kept_tags: ['已保存'],
    tab_date: '',
    rows: [savedRow, sessionRow],
  });

  await h.api.initRuntimeDefaults();

  assert.equal(model.field_3, '');
  assert.equal(model.field_3_null, null);
  assert.deepEqual(model.field_23, []);
  assert.equal(model.field_23_blank, '');
  assert.equal(model.qty, 0);
  assert.equal(model.kept_date, '2026-05-01');
  assert.deepEqual(model.kept_tags, ['已保存']);
  assert.equal(model.tab_date, '');
  assert.equal(savedRow.col_date, '');
  assert.deepEqual(savedRow.col_tags, []);
  assert.equal(savedRow.col_qty, 0);
  assert.equal(savedRow.col_kept, '2026-05-01');
  assert.equal(sessionRow.col_date, '2028-02-29');
  assert.deepEqual(sessionRow.col_tags, ['现场-0948']);
  assert.equal(sessionRow.col_qty, 9);
  assert.equal(sessionRow.col_kept, '2028-02-29');

  const added = addSubformRowToModel(rowsField, []).at(-1) as Record<string, unknown>;
  model.rows = [savedRow, sessionRow, added];
  assert.equal(added.col_date, '2028-02-29');
  assert.deepEqual(added.col_tags, ['现场-0948']);
  assert.equal(added.col_qty, 9);
  assert.equal(isNewSubformRow(savedRow), false);
  assert.equal(isNewSubformRow(sessionRow), true);
  assert.equal(isNewSubformRow(added), true);

  const untouchedSubmit = {
    field_3: model.field_3,
    field_3_null: model.field_3_null,
    field_23: model.field_23,
    field_23_blank: model.field_23_blank,
    qty: model.qty,
    kept_date: model.kept_date,
    kept_tags: model.kept_tags,
    tab_date: model.tab_date,
    savedRow,
  };
  const submitted = JSON.stringify(untouchedSubmit);
  assert.equal(submitted.includes('2028-02-29'), false);
  assert.equal(submitted.includes('现场-0948'), false);
});
