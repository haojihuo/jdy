import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import type { AdvancedSearchFieldMeta, DynamicTableColumn } from '../types';
import { buildInstanceQueryParams } from './instance-query-params';

function column(key: string, type: string): DynamicTableColumn {
  return { key, label: key, type };
}

function advancedField(
  key: string,
  type: string,
  control: AdvancedSearchFieldMeta['control'],
): AdvancedSearchFieldMeta {
  return {
    key,
    schemaFieldId: `fid_${key}`,
    label: key,
    type,
    control,
    options: [],
    dateFormat: 'YYYY-MM-DD',
    dateValueFormat: 'YYYY-MM-DD',
  };
}

function percentField(
  key: string,
  numberDisplay: NonNullable<AdvancedSearchFieldMeta['numberDisplay']> = {
    formatType: 'percent',
    decimalEnabled: false,
    precision: 0,
  },
): AdvancedSearchFieldMeta {
  return { ...advancedField(key, 'number', 'input'), numberDisplay };
}

const baseInput = {
  columns: [] as DynamicTableColumn[],
  advancedSearchFields: [] as AdvancedSearchFieldMeta[],
  advancedSearchModel: {} as Record<string, unknown>,
  keyword: '',
  view: 'all' as const,
  sortField: '',
  sortOrder: null,
};

describe('buildInstanceQueryParams', () => {
  test('不设条件时只带字段类型表，不产生多余入参', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      columns: [column('name', 'input_text'), column('qty', 'number')],
    });

    assert.deepEqual(params.field_types, { name: 'input_text', qty: 'number' });
    assert.equal(params.status, undefined);
    assert.equal(params.filters, undefined);
    assert.equal(params.keyword, undefined);
    assert.equal(params.sort_field, undefined);
  });

  test('视图页签翻成状态过滤，全部视图不带状态', () => {
    assert.equal(buildInstanceQueryParams({ ...baseInput, view: 'draft' }).status, 'draft');
    assert.equal(buildInstanceQueryParams({ ...baseInput, view: 'submitted' }).status, 'submitted');
    assert.equal(buildInstanceQueryParams({ ...baseInput, view: 'all' }).status, undefined);
  });

  test('关键词只搜非子表的显示列', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      columns: [
        column('name', 'input_text'),
        column('lines', 'subform'),
        column('code', 'input_text'),
      ],
      keyword: '  小王  ',
    });

    assert.equal(params.keyword, '小王');
    assert.deepEqual(params.keyword_field_ids, ['name', 'code']);
  });

  test('关键词为空白时不下推搜索条件', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      columns: [column('name', 'input_text')],
      keyword: '   ',
    });

    assert.equal(params.keyword, undefined);
    assert.equal(params.keyword_field_ids, undefined);
  });

  test('文本、下拉、日期都按包含匹配，与原先的单元格文本包含一致', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [
        advancedField('name', 'input_text', 'input'),
        advancedField('level', 'select', 'select'),
        advancedField('at', 'date_time', 'datetime'),
      ],
      advancedSearchModel: { name: ' 王 ', level: 'A', at: '2026-09-17' },
    });

    assert.deepEqual(params.filters, [
      { fieldId: 'name', operator: 'contains', value: ['王'] },
      { fieldId: 'level', operator: 'contains', value: ['A'] },
      { fieldId: 'at', operator: 'contains', value: ['2026-09-17'] },
    ]);
    assert.equal(params.filter_match_mode, 'all');
  });

  test('多选按任一命中匹配，空值被剔除', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [advancedField('tags', 'multi_select', 'multiselect')],
      advancedSearchModel: { tags: ['x', '', '  ', 'y'] },
    });

    assert.deepEqual(params.filters, [
      { fieldId: 'tags', operator: 'contains_any', value: ['x', 'y'] },
    ]);
  });

  test('日期区间下推为区间比较并保留两个槽位', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [advancedField('at', 'date_range', 'daterange')],
      advancedSearchModel: { at: ['2026-09-01', '2026-09-30'] },
    });

    assert.deepEqual(params.filters, [
      { fieldId: 'at', operator: 'range', value: ['2026-09-01', '2026-09-30'] },
    ]);
  });

  test('日期区间只填一端时另一端留空串，让服务端只加单边约束', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [advancedField('at', 'date_range', 'daterange')],
      advancedSearchModel: { at: ['2026-09-01', ''] },
    });

    assert.deepEqual(params.filters, [
      { fieldId: 'at', operator: 'range', value: ['2026-09-01', ''] },
    ]);
  });

  test('条件为空、空数组、纯空白都不下推', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [
        advancedField('a', 'input_text', 'input'),
        advancedField('b', 'multi_select', 'multiselect'),
        advancedField('c', 'date_range', 'daterange'),
        advancedField('d', 'input_text', 'input'),
      ],
      advancedSearchModel: { a: '', b: [], c: ['', ''], d: '   ' },
    });

    assert.equal(params.filters, undefined);
    assert.equal(params.filter_match_mode, undefined);
  });

  test('字段类型表同时登记列与高级搜索字段，供服务端选择比较方式', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      columns: [column('qty', 'number'), column('at', 'date_time')],
      advancedSearchFields: [advancedField('memo', 'textarea', 'input')],
    });

    assert.deepEqual(params.field_types, { qty: 'number', at: 'date_time', memo: 'textarea' });
  });

  test('排序方向按服务端命名下推', () => {
    const columns = [column('qty', 'number')];

    assert.deepEqual(
      {
        sort_field: buildInstanceQueryParams({
          ...baseInput,
          columns,
          sortField: 'qty',
          sortOrder: 'ascending',
        }).sort_field,
        sort_order: buildInstanceQueryParams({
          ...baseInput,
          columns,
          sortField: 'qty',
          sortOrder: 'ascending',
        }).sort_order,
      },
      { sort_field: 'qty', sort_order: 'asc' },
    );

    assert.equal(
      buildInstanceQueryParams({
        ...baseInput,
        columns,
        sortField: 'qty',
        sortOrder: 'descending',
      }).sort_order,
      'desc',
    );
  });

  test('清空排序方向后不下推排序', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      columns: [column('qty', 'number')],
      sortField: 'qty',
      sortOrder: null,
    });

    assert.equal(params.sort_field, undefined);
    assert.equal(params.sort_order, undefined);
  });

  test('子表列与未知列的排序不下推', () => {
    const columns = [column('lines', 'subform'), column('name', 'input_text')];

    assert.equal(
      buildInstanceQueryParams({
        ...baseInput,
        columns,
        sortField: 'lines',
        sortOrder: 'ascending',
      }).sort_field,
      undefined,
    );

    assert.equal(
      buildInstanceQueryParams({
        ...baseInput,
        columns,
        sortField: 'ghost',
        sortOrder: 'ascending',
      }).sort_field,
      undefined,
    );
  });

  test('普通数字、文本和选择类条件保持原样', () => {
    const params = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [
        advancedField('qty', 'number', 'input'),
        advancedField('name', 'input_text', 'input'),
        percentField('field_9'),
      ],
      advancedSearchModel: { qty: '50', name: '王', field_9: '' },
    });

    assert.deepEqual(params.filters, [
      { fieldId: 'qty', operator: 'contains', value: ['50'] },
      { fieldId: 'name', operator: 'contains', value: ['王'] },
    ]);
    assert.equal(params.filter_match_mode, 'all');
  });

  test('百分比按显示文本原样提交，只去掉首尾空白', () => {
    const typedValues = ['50', '50%', '13', '5', '0'];

    for (const typed of typedValues) {
      const params = buildInstanceQueryParams({
        ...baseInput,
        columns: [column('field_9', 'number')],
        advancedSearchFields: [percentField('field_9')],
        advancedSearchModel: { field_9: `  ${typed}  ` },
      });
      const filter = params.filters?.[0];

      assert.deepEqual(filter, {
        fieldId: 'field_9',
        operator: 'contains',
        value: [typed],
        match_target: 'display',
      });
      assert.deepEqual(Object.keys(filter ?? {}).sort(), [
        'fieldId',
        'match_target',
        'operator',
        'value',
      ]);
      assert.equal(params.field_types?.field_9, 'number');
    }
  });

  test('百分比空白条件不下推', () => {
    const empty = buildInstanceQueryParams({
      ...baseInput,
      advancedSearchFields: [percentField('field_9')],
      advancedSearchModel: { field_9: '   ' },
    });
    assert.equal(empty.filters, undefined);
  });
});
