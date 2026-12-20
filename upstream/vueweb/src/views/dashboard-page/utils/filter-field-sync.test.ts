import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  filterCatalogsReady,
  resolveFilterFieldSync,
  shouldRequestFieldCatalog,
} from './filter-field-sync';

const fields = [
  { fieldId: 'field_1', fieldName: '姓名', fieldType: 'text' },
  { fieldId: 'field_2', fieldName: '班级', fieldType: 'text' },
];

test('数据源列表或字段目录未成功时不检查已有筛选字段', () => {
  const base = {
    datasetIds: ['form:29'],
    datasetSourceTypes: ['form' as const],
    formCatalogStatus: 'success' as const,
    dataFactoryCatalogStatus: 'idle' as const,
    listedFormIds: ['form:29'],
    listedFactoryIds: [],
    fieldStatus: { 'form:29': 'success' as const },
  };
  assert.equal(
    filterCatalogsReady({ ...base, formCatalogStatus: 'loading', fieldStatus: {} }),
    false,
  );
  assert.equal(filterCatalogsReady({ ...base, fieldStatus: { 'form:29': 'loading' } }), false);
  assert.equal(filterCatalogsReady({ ...base, fieldStatus: { 'form:29': 'idle' } }), false);
  assert.equal(filterCatalogsReady(base), true);
  assert.equal(
    filterCatalogsReady({
      ...base,
      fieldStatus: { 'form:29': 'success' },
      listedFormIds: ['form:29'],
    }),
    true,
  );
});

test('多个关联数据源要等全部字段目录成功，空列表也算成功', () => {
  const waiting = filterCatalogsReady({
    datasetIds: ['form:29', 'form:30'],
    datasetSourceTypes: ['form', 'form'],
    formCatalogStatus: 'success',
    dataFactoryCatalogStatus: 'idle',
    listedFormIds: ['form:29', 'form:30'],
    listedFactoryIds: [],
    fieldStatus: { 'form:29': 'success', 'form:30': 'loading' },
  });
  const emptyLoaded = filterCatalogsReady({
    datasetIds: ['form:29'],
    datasetSourceTypes: ['form'],
    formCatalogStatus: 'success',
    dataFactoryCatalogStatus: 'idle',
    listedFormIds: ['form:29'],
    listedFactoryIds: [],
    fieldStatus: { 'form:29': 'success' },
  });
  const failed = filterCatalogsReady({
    datasetIds: ['form:29'],
    datasetSourceTypes: ['form'],
    formCatalogStatus: 'success',
    dataFactoryCatalogStatus: 'idle',
    listedFormIds: ['form:29'],
    listedFactoryIds: [],
    fieldStatus: { 'form:29': 'error' },
  });
  assert.equal(waiting, false);
  assert.equal(emptyLoaded, true);
  assert.equal(failed, false);
});

test('已保存的非第一字段在加载完成后原样保留，失效时不替换成第一字段', () => {
  const saved = {
    ready: true,
    currentFieldId: 'field_2',
    currentFieldName: '班级',
    currentFieldType: 'text',
    commonFields: fields,
  };
  assert.deepEqual(resolveFilterFieldSync({ ...saved, ready: false }), {
    action: 'wait',
    fieldId: 'field_2',
  });
  assert.deepEqual(resolveFilterFieldSync(saved), { action: 'keep', fieldId: 'field_2' });
  assert.deepEqual(resolveFilterFieldSync({ ...saved, commonFields: fields.slice(0, 1) }), {
    action: 'invalid',
    fieldId: 'field_2',
  });
  assert.deepEqual(
    resolveFilterFieldSync({
      ready: true,
      currentFieldId: '',
      currentFieldName: '',
      currentFieldType: '',
      commonFields: fields,
    }),
    { action: 'init', fieldId: 'field_1' },
  );
});

test('查看已有配置不改字段编码，主动更换关联后才映射到同名新字段', () => {
  const input = {
    ready: true,
    currentFieldId: 'field_2',
    currentFieldName: '班级',
    currentFieldType: 'text',
    commonFields: [{ fieldId: 'field_5', fieldName: '班级', fieldType: 'text' }],
  };
  assert.deepEqual(resolveFilterFieldSync(input), { action: 'keep', fieldId: 'field_2' });
  assert.deepEqual(resolveFilterFieldSync({ ...input, relink: true }), {
    action: 'remap',
    fieldId: 'field_5',
  });
  assert.deepEqual(resolveFilterFieldSync({ ...input, relink: true, ready: false }), {
    action: 'wait',
    fieldId: 'field_2',
  });
  assert.deepEqual(
    resolveFilterFieldSync({
      ...input,
      relink: true,
      commonFields: [{ fieldId: 'field_9', fieldName: '年龄', fieldType: 'number' }],
    }),
    { action: 'invalid', fieldId: 'field_2' },
  );
});

test('字段目录失败后允许受控重试，加载中和成功不重复请求', () => {
  assert.equal(shouldRequestFieldCatalog(undefined), true);
  assert.equal(shouldRequestFieldCatalog('idle'), true);
  assert.equal(shouldRequestFieldCatalog('error'), true);
  assert.equal(shouldRequestFieldCatalog('loading'), false);
  assert.equal(shouldRequestFieldCatalog('success'), false);
});
