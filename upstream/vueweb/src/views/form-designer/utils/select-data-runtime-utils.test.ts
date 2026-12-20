import { AxiosError, AxiosHeaders } from 'axios';
import { describe, expect, it } from 'vitest';
import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import {
  SELECT_DATA_FILTER_OPERATOR_LABEL,
  type SelectDataFilterOperator,
  applySelectDataFillRules,
  applySelectDataFillRulesFromDetails,
  buildPickerTableGroups,
  buildSelectDataServerQuery,
  collectSelectDataFilterFormFieldValues,
  defaultSelectDataFilterOperator,
  extractFieldValueFromDetail,
  formatSelectDataCellValue,
  instanceMatchesSelectDataFilters,
  isSelectDataSourceDeletedError,
  isSelectDataSourceNotFoundError,
  normalizeSelectDataFilterOperator,
  readSelectDataSpecialSettings,
  readSelectDataUploadItems,
  selectDataFilterOperatorsForFieldType,
} from './select-data-runtime-utils';

function fieldItem(overrides: Partial<FormDesignerDisplayFieldItem>): FormDesignerDisplayFieldItem {
  return {
    field_id: 'f1',
    code: 'name',
    label: '名称',
    type: 'input_text',
    parent_field_id: null,
    subform_field_id: null,
    depth: 0,
    display_path: '名称',
    selectable: true,
    is_subform_container: false,
    order: 0,
    ...overrides,
  };
}

function httpError(status: number, data: Record<string, unknown> = {}): AxiosError {
  const config = { headers: new AxiosHeaders() };
  return new AxiosError('request failed', 'ERR_BAD_REQUEST', config, null, {
    status,
    statusText: '',
    data,
    headers: {},
    config,
  });
}

describe('isSelectDataSourceDeletedError', () => {
  it('only matches a 404 carrying SOURCE_FORM_DELETED', () => {
    expect(isSelectDataSourceDeletedError(httpError(404, { code: 'SOURCE_FORM_DELETED' }))).toBe(
      true,
    );
  });

  it('does not treat an undesigned form or other errors as deleted', () => {
    expect(
      isSelectDataSourceDeletedError(httpError(404, { message: 'definition not found' })),
    ).toBe(false);
    expect(isSelectDataSourceDeletedError(httpError(403, { code: 'SOURCE_FORM_DELETED' }))).toBe(
      false,
    );
    expect(isSelectDataSourceDeletedError(new Error('network'))).toBe(false);
  });
});

describe('isSelectDataSourceNotFoundError', () => {
  it('treats a 404 response as a deleted source', () => {
    expect(isSelectDataSourceNotFoundError(httpError(404))).toBe(true);
  });

  it('does not treat permission or server errors as a deleted source', () => {
    expect(isSelectDataSourceNotFoundError(httpError(403))).toBe(false);
    expect(isSelectDataSourceNotFoundError(httpError(502))).toBe(false);
  });

  it('ignores non-http errors', () => {
    expect(isSelectDataSourceNotFoundError(new Error('network'))).toBe(false);
    expect(isSelectDataSourceNotFoundError(null)).toBe(false);
  });
});

describe('collectSelectDataFilterFormFieldValues', () => {
  const dialogFieldBySchemaId = new Map<string, Record<string, unknown>>([
    ['target-f', { key: 'field_f', schemaFieldId: 'target-f' }],
  ]);
  const formFieldFilter = {
    id: '1',
    sourceFieldId: 'src',
    sourceDisplayPath: '客户名称',
    operator: 'eq' as const,
    valueType: 'form_field' as const,
    targetFieldId: 'target-f',
    targetFieldLabel: 'F',
    staticValue: '',
  };
  const staticFilter = {
    ...formFieldFilter,
    id: '2',
    valueType: 'static' as const,
    targetFieldId: '',
    staticValue: '固定值',
  };

  it('only reads current form fields referenced by form_field filters', () => {
    const model = { field_f: 'abc', other: 'x' };
    expect(
      collectSelectDataFilterFormFieldValues(
        [formFieldFilter, staticFilter],
        dialogFieldBySchemaId,
        model,
      ),
    ).toEqual(['abc']);
  });

  it('is unaffected by edits to unreferenced fields', () => {
    const filters = [formFieldFilter, staticFilter];
    const before = collectSelectDataFilterFormFieldValues(filters, dialogFieldBySchemaId, {
      field_f: 'abc',
      other: '1',
    });
    const after = collectSelectDataFilterFormFieldValues(filters, dialogFieldBySchemaId, {
      field_f: 'abc',
      other: '12345',
    });
    expect(JSON.stringify(after)).toBe(JSON.stringify(before));
  });

  it('returns nothing when there are no form_field filters', () => {
    expect(
      collectSelectDataFilterFormFieldValues([staticFilter], dialogFieldBySchemaId, {
        field_f: 'abc',
      }),
    ).toEqual([]);
  });

  it('yields undefined for a target field missing from the form', () => {
    expect(
      collectSelectDataFilterFormFieldValues(
        [{ ...formFieldFilter, targetFieldId: 'gone' }],
        dialogFieldBySchemaId,
        { field_f: 'abc' },
      ),
    ).toEqual([undefined]);
  });
});

describe('formatSelectDataCellValue', () => {
  const imageItem = { name: 'a.png', size: 2400, type: 'image/png', uid: 'u1' };

  it('shows the file name for a single image and a count for multiple', () => {
    expect(formatSelectDataCellValue([imageItem], 'image_upload')).toBe('a.png');
    expect(formatSelectDataCellValue([imageItem, imageItem, imageItem], 'image_upload')).toBe(
      '共 3 张图片',
    );
  });

  it('counts attachments with their own wording', () => {
    expect(formatSelectDataCellValue([imageItem, imageItem], 'attachment')).toBe('共 2 个附件');
  });

  it('accepts upload values persisted as a JSON string', () => {
    expect(formatSelectDataCellValue(JSON.stringify([imageItem]), 'image_upload')).toBe('a.png');
  });

  it('falls back to a generic label when the upload item has no name', () => {
    expect(formatSelectDataCellValue([{ uid: 'u1' }], 'image_upload')).toBe('图片');
    expect(formatSelectDataCellValue([{ uid: 'u1' }], 'attachment')).toBe('附件');
  });

  it('never renders [object Object] for object values', () => {
    // 成员/部门存的是 { id, name }，之前会被 String() 成 [object Object]
    expect(formatSelectDataCellValue({ id: 7, name: '小王' })).toBe('小王');
    expect(
      formatSelectDataCellValue([
        { id: 7, name: '小王' },
        { id: 8, name: '小李' },
      ]),
    ).toBe('小王, 小李');
    expect(formatSelectDataCellValue([imageItem, imageItem])).not.toContain('[object Object]');
  });

  it('exposes upload items with name and url for thumbnail rendering', () => {
    const withUrl = { ...imageItem, url: 'https://cdn/a.png' };
    expect(readSelectDataUploadItems([withUrl, imageItem])).toEqual([
      { name: 'a.png', url: 'https://cdn/a.png' },
      { name: 'a.png', url: '' },
    ]);
    // 无 url 的项不能预览，但仍要计入数量
    expect(readSelectDataUploadItems([imageItem, imageItem])).toHaveLength(2);
    expect(readSelectDataUploadItems(JSON.stringify([withUrl]))[0]?.url).toBe('https://cdn/a.png');
    expect(readSelectDataUploadItems(null)).toEqual([]);
    expect(readSelectDataUploadItems('选项1')).toEqual([]);
  });

  it('keeps plain scalar and array behaviour unchanged', () => {
    expect(formatSelectDataCellValue('选项1')).toBe('选项1');
    expect(formatSelectDataCellValue(0)).toBe('0');
    expect(formatSelectDataCellValue(['选项1', '选项2'])).toBe('选项1, 选项2');
    expect(formatSelectDataCellValue(null)).toBe('');
    expect(formatSelectDataCellValue(undefined)).toBe('');
  });
});

describe('instanceMatchesSelectDataFilters', () => {
  it('requires current form target value for form_field filters', () => {
    const sourceItem = fieldItem({ field_id: 'src', code: 'customer', display_path: '客户名称' });
    const byId = new Map([['src', sourceItem]]);
    const byPath = new Map([['客户名称', sourceItem]]);
    const dialogFieldBySchemaId = new Map([
      [
        'target-1',
        {
          key: 'customer_name',
          schemaFieldId: 'target-1',
        },
      ],
    ]);

    const detail = {
      root_values: { customer: '测试客户-02' },
      subform_values: {},
    };

    const noInput = instanceMatchesSelectDataFilters({
      detail,
      filters: [
        {
          id: '1',
          sourceFieldId: 'src',
          sourceDisplayPath: '客户名称',
          operator: 'eq',
          valueType: 'form_field',
          targetFieldId: 'target-1',
          targetFieldLabel: '客户名称',
          staticValue: '',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: { customer_name: '' },
      dialogFieldBySchemaId,
    });

    expect(noInput).toBe(false);

    const matched = instanceMatchesSelectDataFilters({
      detail,
      filters: [
        {
          id: '1',
          sourceFieldId: 'src',
          sourceDisplayPath: '客户名称',
          operator: 'eq',
          valueType: 'form_field',
          targetFieldId: 'target-1',
          targetFieldLabel: '客户名称',
          staticValue: '',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: { customer_name: '测试客户-02' },
      dialogFieldBySchemaId,
    });

    expect(matched).toBe(true);

    const notMatched = instanceMatchesSelectDataFilters({
      detail,
      filters: [
        {
          id: '1',
          sourceFieldId: 'src',
          sourceDisplayPath: '客户名称',
          operator: 'eq',
          valueType: 'form_field',
          targetFieldId: 'target-1',
          targetFieldLabel: '客户名称',
          staticValue: '',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: { customer_name: '其他客户' },
      dialogFieldBySchemaId,
    });

    expect(notMatched).toBe(false);
  });

  it('matches form_field filters using Runtime dialog field id as model key', () => {
    const sourceItem = fieldItem({ field_id: 'src', code: 'customer', display_path: '客户名称' });
    const byId = new Map([['src', sourceItem]]);
    const byPath = new Map([['客户名称', sourceItem]]);
    const dialogFieldBySchemaId = new Map([
      [
        'target-tabs-age',
        {
          id: 'target-tabs-age',
          type: 'number',
          label: '年龄',
          parentId: 'field_tabs',
          containerType: 'tabs',
        },
      ],
    ]);

    const detail = {
      root_values: { customer: '测试客户-02' },
      subform_values: {},
    };

    const matched = instanceMatchesSelectDataFilters({
      detail,
      filters: [
        {
          id: '1',
          sourceFieldId: 'src',
          sourceDisplayPath: '客户名称',
          operator: 'eq',
          valueType: 'form_field',
          targetFieldId: 'target-tabs-age',
          targetFieldLabel: '年龄',
          staticValue: '',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: { 'target-tabs-age': '测试客户-02' },
      dialogFieldBySchemaId,
    });

    expect(matched).toBe(true);
  });

  it('reads root_values by field_id when code is empty', () => {
    const item = fieldItem({ field_id: 'legacy-id', code: '', display_path: '产品编码' });
    const value = extractFieldValueFromDetail(
      { root_values: { 'legacy-id': 'vaaa' }, subform_values: {} },
      item,
    );
    expect(value).toBe('vaaa');
  });

  it('filters date_time field by static range', () => {
    const sourceItem = fieldItem({
      field_id: 'dt',
      code: 'event_time',
      display_path: '日期时间',
      type: 'date_time',
    });
    const byId = new Map([['dt', sourceItem]]);
    const byPath = new Map([['日期时间', sourceItem]]);

    const inRange = instanceMatchesSelectDataFilters({
      detail: { root_values: { event_time: '2026-06-26' }, subform_values: {} },
      filters: [
        {
          id: '1',
          sourceFieldId: 'dt',
          sourceDisplayPath: '日期时间',
          operator: 'range',
          valueType: 'static',
          targetFieldId: '',
          targetFieldLabel: '',
          staticValue: '["2026-06-25","2026-06-28"]',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: {},
      dialogFieldBySchemaId: new Map(),
    });

    expect(inRange).toBe(true);

    const outOfRange = instanceMatchesSelectDataFilters({
      detail: { root_values: { event_time: '2026-06-01' }, subform_values: {} },
      filters: [
        {
          id: '1',
          sourceFieldId: 'dt',
          sourceDisplayPath: '日期时间',
          operator: 'range',
          valueType: 'static',
          targetFieldId: '',
          targetFieldLabel: '',
          staticValue: '["2026-06-25","2026-06-28"]',
        },
      ],
      matchMode: 'all',
      fieldById: byId,
      fieldByPath: byPath,
      currentFormModel: {},
      dialogFieldBySchemaId: new Map(),
    });

    expect(outOfRange).toBe(false);
  });
});

describe('readSelectDataSpecialSettings sort rule', () => {
  it('defaults to ascending and only accepts desc', () => {
    expect(readSelectDataSpecialSettings({}).sortOrder).toBe('asc');
    expect(readSelectDataSpecialSettings({ sortOrder: 'desc' }).sortOrder).toBe('desc');
    expect(readSelectDataSpecialSettings({ sortOrder: 'DESC' }).sortOrder).toBe('asc');
    expect(readSelectDataSpecialSettings({ sortField: ' 价格 ' }).sortField).toBe('价格');
  });
});

describe('buildSelectDataServerQuery', () => {
  const codeItem = fieldItem({
    field_id: 'f_code',
    code: 'code',
    label: '编码',
    display_path: '编码',
  });
  const qtyItem = fieldItem({
    field_id: 'f_qty',
    code: 'qty',
    label: '数量',
    type: 'number',
    display_path: '数量',
  });
  const lineItem = fieldItem({
    field_id: 'f_price',
    code: 'price',
    label: '单价',
    type: 'number',
    subform_field_id: 'sf_lines',
    display_path: '明细.单价',
  });
  const allItems = [codeItem, qtyItem, lineItem];

  function build(overrides: Partial<Parameters<typeof buildSelectDataServerQuery>[0]> = {}) {
    return buildSelectDataServerQuery({
      groups: buildPickerTableGroups(allItems, ['编码', '数量']),
      filters: [],
      filterMatchMode: 'all',
      sortField: '',
      sortOrder: 'asc',
      fieldById: new Map(allItems.map((item) => [item.field_id, item])),
      fieldByPath: new Map(allItems.map((item) => [item.display_path, item])),
      currentFormModel: {},
      dialogFieldBySchemaId: new Map(),
      ...overrides,
    });
  }

  function queryOf(overrides: Partial<Parameters<typeof buildSelectDataServerQuery>[0]> = {}) {
    const plan = build(overrides);
    if (plan.kind !== 'query') throw new Error('expected a query plan');
    return plan.query;
  }

  function filterOf(overrides: Record<string, unknown> = {}) {
    return {
      id: 'c1',
      sourceFieldId: 'f_code',
      sourceDisplayPath: '编码',
      operator: 'eq' as SelectDataFilterOperator,
      valueType: 'static' as const,
      targetFieldId: '',
      targetFieldLabel: '',
      staticValue: 'A1',
      ...overrides,
    };
  }

  it('maps display columns to field keys and per-type compare semantics', () => {
    const query = queryOf();

    expect(query.field_ids).toEqual(['code', 'qty']);
    expect(query.keyword_field_ids).toEqual(['code', 'qty']);
    expect(query.field_types.code).toBe('text');
    expect(query.field_types.qty).toBe('number');
  });

  it('declares subform containers with dotted value keys', () => {
    const query = queryOf({
      groups: buildPickerTableGroups(allItems, ['编码', '明细.单价']),
    });

    expect(query.subform_specs).toEqual([
      { container_code: '明细', container_field_id: 'sf_lines', value_keys: ['price'] },
    ]);
    // 子表列不能混进主表字段表，否则服务端会当成 root_values 的键去取
    expect(query.field_ids).toEqual(['code']);
    expect(query.field_types['明细.price']).toBe('number');
  });

  it('pushes static conditions down untouched', () => {
    expect(queryOf({ filters: [filterOf()] }).filters).toEqual([
      { fieldId: 'code', operator: 'eq', value: ['A1'] },
    ]);
  });

  it('resolves conditions that reference a current form field into literals', () => {
    const query = queryOf({
      filters: [filterOf({ valueType: 'form_field', targetFieldId: 't1', staticValue: '' })],
      currentFormModel: { widget_1: '  A9  ' },
      dialogFieldBySchemaId: new Map([['t1', { key: 'widget_1', id: 'widget_1' }]]),
    });

    expect(query.filters).toEqual([{ fieldId: 'code', operator: 'eq', value: ['A9'] }]);
  });

  it('pushes a department multi value by id instead of its name', () => {
    const dept = fieldItem({
      field_id: 'f_dept',
      code: 'dept',
      label: '部门',
      type: 'department_picker',
      display_path: '部门',
    });
    const items = [...allItems, dept];
    const query = queryOf({
      filters: [
        filterOf({
          sourceFieldId: 'f_dept',
          sourceDisplayPath: '部门',
          operator: 'in',
          valueType: 'form_field',
          targetFieldId: 't_dept',
          staticValue: '',
        }),
      ],
      fieldById: new Map(items.map((item) => [item.field_id, item])),
      fieldByPath: new Map(items.map((item) => [item.display_path, item])),
      currentFormModel: {
        widget_dept: [{ id: 'd1', name: 'dot测试部-20261023' }],
      },
      dialogFieldBySchemaId: new Map([['t_dept', { key: 'widget_dept', id: 'widget_dept' }]]),
    });

    expect(query.filters).toEqual([{ fieldId: 'dept', operator: 'in', value: ['d1'] }]);
    expect(query.field_types.dept).toBe('department');
  });

  /**
   * 客户端在右值取不到内容时判定为不匹配。改走服务端后必须同口径返回空，
   * 否则会把本该被过滤掉的记录全部放出来。
   */
  it('yields an empty plan when a referenced form field has no value', () => {
    const plan = build({
      filters: [filterOf({ valueType: 'form_field', targetFieldId: 't1', staticValue: '' })],
      currentFormModel: { widget_1: '' },
      dialogFieldBySchemaId: new Map([['t1', { key: 'widget_1', id: 'widget_1' }]]),
    });

    expect(plan.kind).toBe('empty');
  });

  it('yields an empty plan when a list operator has no configured values', () => {
    expect(build({ filters: [filterOf({ operator: 'in', staticValue: '' })] }).kind).toBe('empty');
  });

  it('splits list operator values from json and comma forms alike', () => {
    const json = queryOf({ filters: [filterOf({ operator: 'in', staticValue: '["A","B"]' })] });
    const csv = queryOf({ filters: [filterOf({ operator: 'in', staticValue: 'A, B' })] });

    expect(json.filters[0].value).toEqual(['A', 'B']);
    expect(csv.filters[0].value).toEqual(['A', 'B']);
  });

  it('keeps both slots for a number range and drops an entirely empty one', () => {
    function rangeFilter(staticValue: string) {
      return [
        filterOf({
          sourceFieldId: 'f_qty',
          sourceDisplayPath: '数量',
          operator: 'range',
          staticValue,
        }),
      ];
    }

    expect(queryOf({ filters: rangeFilter('["1","10"]') }).filters[0].value).toEqual(['1', '10']);
    // 只填一端仍然下推，服务端按单边界处理
    expect(queryOf({ filters: rangeFilter('["5",""]') }).filters[0].value).toEqual(['5', '']);
    expect(build({ filters: rangeFilter('') }).kind).toBe('empty');
  });

  it('sends no value for operators that take none', () => {
    expect(
      queryOf({ filters: [filterOf({ operator: 'not_empty', staticValue: '' })] }).filters,
    ).toEqual([{ fieldId: 'code', operator: 'not_empty', value: [] }]);
  });

  /**
   * 定位不到源字段时客户端判定为恒真、不参与过滤，改走服务端后要保持一致，
   * 不能因为翻译不出条件就当作「无匹配」而清空列表。
   */
  it('drops conditions whose source field cannot be resolved', () => {
    const query = queryOf({
      filters: [filterOf({ sourceFieldId: 'ghost', sourceDisplayPath: 'missing' })],
    });

    expect(query.filters).toEqual([]);
  });

  it('treats an unresolvable condition as a true branch under any-match mode', () => {
    const query = queryOf({
      filterMatchMode: 'any',
      filters: [
        filterOf({ sourceFieldId: 'ghost', sourceDisplayPath: 'missing' }),
        filterOf({ id: 'c2' }),
      ],
    });

    // 或的一支恒真则整体恒真，不下推任何条件
    expect(query.filters).toEqual([]);
  });

  it('keeps the satisfiable branches under any-match mode', () => {
    const query = queryOf({
      filterMatchMode: 'any',
      filters: [
        filterOf({ operator: 'in', staticValue: '' }),
        filterOf({ id: 'c2', staticValue: 'B2' }),
      ],
    });

    expect(query.filters).toEqual([{ fieldId: 'code', operator: 'eq', value: ['B2'] }]);
  });

  it('yields an empty plan when every any-match branch is unsatisfiable', () => {
    const plan = build({
      filterMatchMode: 'any',
      filters: [
        filterOf({ operator: 'in', staticValue: '' }),
        filterOf({ id: 'c2', operator: 'in', staticValue: '' }),
      ],
    });

    expect(plan.kind).toBe('empty');
  });

  it('declares the container for a filtered but undisplayed subform column', () => {
    const query = queryOf({
      filters: [
        filterOf({ sourceFieldId: 'f_price', sourceDisplayPath: '明细.单价', staticValue: '9' }),
      ],
    });

    expect(query.filters[0].fieldId).toBe('明细.price');
    expect(query.subform_specs).toEqual([
      { container_code: '明细', container_field_id: 'sf_lines', value_keys: ['price'] },
    ]);
  });

  it('passes root sort fields through and ignores subform ones', () => {
    const rootSort = queryOf({ sortField: '数量', sortOrder: 'desc' });
    expect(rootSort.sort_field).toBe('qty');
    expect(rootSort.sort_order).toBe('desc');

    expect(queryOf({ sortField: '明细.单价' }).sort_field).toBe('');
  });
});

describe('selectDataFilterOperatorsForFieldType', () => {
  function labelsOf(type: string): string[] {
    return selectDataFilterOperatorsForFieldType(type).map(
      (op) => SELECT_DATA_FILTER_OPERATOR_LABEL[op],
    );
  }

  it('gives each component type the operator subset its semantics support', () => {
    expect(labelsOf('input_text')).toEqual([
      '等于',
      '不等于',
      '包含',
      '不包含',
      '为空',
      '不为空',
      '等于任意一个',
      '不等于任意一个',
    ]);
    expect(labelsOf('number')).toEqual([
      '等于',
      '不等于',
      '大于',
      '大于等于',
      '小于',
      '小于等于',
      '为空',
      '不为空',
      '选择范围',
    ]);
    expect(labelsOf('date_time')).toEqual([
      '选择范围',
      '等于',
      '不等于',
      '大于等于',
      '小于等于',
      '为空',
      '不为空',
    ]);
    expect(labelsOf('checkbox')).toEqual(['包含任意一个', '同时包含', '为空', '不为空']);
    expect(labelsOf('member_picker')).toEqual(['等于任意一个', '等于', '不等于', '为空', '不为空']);
    // 多行文本没有「等于」：整段内容对不上某一句是常态
    expect(labelsOf('textarea')).toEqual(['包含', '不包含', '为空', '不为空']);
  });

  it('keeps single/multi picks on the same footing as their sibling types', () => {
    expect(labelsOf('radio')).toEqual(labelsOf('input_text'));
    expect(labelsOf('select')).toEqual(labelsOf('input_text'));
    expect(labelsOf('serial_number')).toEqual(labelsOf('input_text'));
    expect(labelsOf('multi_select')).toEqual(labelsOf('checkbox'));
    expect(labelsOf('member_multi')).toEqual(labelsOf('checkbox'));
    expect(labelsOf('department_multi')).toEqual(labelsOf('checkbox'));
    expect(labelsOf('department_picker')).toEqual(labelsOf('member_picker'));
    expect(labelsOf('date_range')).toEqual(labelsOf('date_time'));
  });

  it('defaults to the first operator of the type and drops operators the new type lacks', () => {
    expect(defaultSelectDataFilterOperator('number')).toBe('eq');
    expect(defaultSelectDataFilterOperator('date_time')).toBe('range');
    expect(defaultSelectDataFilterOperator('checkbox')).toBe('contains_any');
    expect(defaultSelectDataFilterOperator('member_picker')).toBe('in');

    // 文本的「包含」换到复选框组后不成立，退回该类型第一项
    expect(normalizeSelectDataFilterOperator('checkbox', 'contains')).toBe('contains_any');
    expect(normalizeSelectDataFilterOperator('number', 'gt')).toBe('gt');
  });
});

describe('instanceMatchesSelectDataFilters operator semantics', () => {
  function matchWith(input: {
    sourceType: string;
    sourceValue: unknown;
    operator: SelectDataFilterOperator;
    staticValue?: string;
    formFieldValue?: unknown;
  }): boolean {
    const sourceItem = fieldItem({
      field_id: 'src',
      code: 'val',
      display_path: '源字段',
      type: input.sourceType,
    });
    const useFormField = input.formFieldValue !== undefined;
    return instanceMatchesSelectDataFilters({
      detail: { root_values: { val: input.sourceValue }, subform_values: {} },
      filters: [
        {
          id: '1',
          sourceFieldId: 'src',
          sourceDisplayPath: '源字段',
          operator: input.operator,
          valueType: useFormField ? 'form_field' : 'static',
          targetFieldId: useFormField ? 'target-1' : '',
          targetFieldLabel: '',
          staticValue: input.staticValue ?? '',
        },
      ],
      matchMode: 'all',
      fieldById: new Map([['src', sourceItem]]),
      fieldByPath: new Map([['源字段', sourceItem]]),
      currentFormModel: { target_key: input.formFieldValue },
      dialogFieldBySchemaId: new Map([['target-1', { key: 'target_key' }]]),
    });
  }

  it('compares numbers numerically instead of as strings', () => {
    // 字符串比较会把 '10' 判成小于 '9'
    expect(
      matchWith({ sourceType: 'number', sourceValue: 10, operator: 'gt', staticValue: '9' }),
    ).toBe(true);
    expect(
      matchWith({ sourceType: 'number', sourceValue: 10, operator: 'lt', staticValue: '9' }),
    ).toBe(false);
    expect(
      matchWith({ sourceType: 'number', sourceValue: '5.0', operator: 'eq', staticValue: '5' }),
    ).toBe(true);
    expect(
      matchWith({ sourceType: 'number', sourceValue: 7, operator: 'range', staticValue: '[5,9]' }),
    ).toBe(true);
    expect(
      matchWith({ sourceType: 'number', sourceValue: 12, operator: 'range', staticValue: '[5,9]' }),
    ).toBe(false);
  });

  it('treats multi-value fields as sets, not substrings', () => {
    const source = ['苹果', '香蕉'];
    expect(
      matchWith({
        sourceType: 'checkbox',
        sourceValue: source,
        operator: 'contains_any',
        staticValue: '["香蕉","西瓜"]',
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'checkbox',
        sourceValue: source,
        operator: 'contains_all',
        staticValue: '["香蕉","西瓜"]',
      }),
    ).toBe(false);
    expect(
      matchWith({
        sourceType: 'checkbox',
        sourceValue: source,
        operator: 'contains_all',
        staticValue: '["苹果","香蕉"]',
      }),
    ).toBe(true);
    // 子串式「包含」在集合上会误判：苹果派 不是勾选项之一
    expect(
      matchWith({
        sourceType: 'checkbox',
        sourceValue: source,
        operator: 'contains_any',
        staticValue: '["苹果派"]',
      }),
    ).toBe(false);
  });

  it('matches 等于任意一个 against a list of values', () => {
    expect(
      matchWith({
        sourceType: 'input_text',
        sourceValue: '张三',
        operator: 'in',
        staticValue: '["张三","李四"]',
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'input_text',
        sourceValue: '王五',
        operator: 'in',
        staticValue: '["张三","李四"]',
      }),
    ).toBe(false);
    expect(
      matchWith({
        sourceType: 'input_text',
        sourceValue: '王五',
        operator: 'not_in',
        staticValue: '["张三","李四"]',
      }),
    ).toBe(true);
    // 逗号分隔的旧值仍然认
    expect(
      matchWith({
        sourceType: 'input_text',
        sourceValue: '张三',
        operator: 'in',
        staticValue: '张三,李四',
      }),
    ).toBe(true);
  });

  it('matches a department by id when names have changed', () => {
    expect(
      matchWith({
        sourceType: 'department_picker',
        sourceValue: { id: 'a', name: '旧部门名' },
        operator: 'in',
        formFieldValue: [{ id: 'a', name: 'dot测试部-20261023' }],
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'department_picker',
        sourceValue: { id: 'b', name: 'dot测试部-20261023' },
        operator: 'in',
        formFieldValue: [{ id: 'a', name: 'dot测试部-20261023' }],
      }),
    ).toBe(false);
    expect(
      matchWith({
        sourceType: 'department_picker',
        sourceValue: { id: 12, name: '甲' },
        operator: 'eq',
        formFieldValue: { id: '12', name: '乙' },
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'department_picker',
        sourceValue: { id: 'a', name: '旧部门名' },
        operator: 'eq',
        staticValue: '旧部门名',
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'member_picker',
        sourceValue: { id: 'm1', name: 'dot测试成员05' },
        operator: 'eq',
        formFieldValue: { id: 'm1', name: '改名后的成员' },
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'department_multi',
        sourceValue: [{ id: 'a', name: '甲' }],
        operator: 'contains_all',
        formFieldValue: [
          { id: 'a', name: '甲改名' },
          { id: 'b', name: '乙' },
        ],
      }),
    ).toBe(false);
    expect(
      matchWith({
        sourceType: 'department_multi',
        sourceValue: [{ id: 'b', name: '乙' }],
        operator: 'contains_any',
        formFieldValue: [
          { id: 'a', name: '甲' },
          { id: 'b', name: '乙改名' },
        ],
      }),
    ).toBe(true);
  });

  it('reads the current form field as a list for set operators', () => {
    expect(
      matchWith({
        sourceType: 'member_multi',
        sourceValue: ['张三', '李四'],
        operator: 'contains_any',
        formFieldValue: ['李四'],
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'member_multi',
        sourceValue: ['张三', '李四'],
        operator: 'contains_all',
        formFieldValue: ['李四', '王五'],
      }),
    ).toBe(false);
  });

  it('keeps legacy number configs on text comparison for operators numbers no longer offer', () => {
    // 改版前数字字段给的是文本那套，存量里可能留着「包含」，不能一律判成命中
    expect(
      matchWith({
        sourceType: 'number',
        sourceValue: 1234,
        operator: 'contains',
        staticValue: '23',
      }),
    ).toBe(true);
    expect(
      matchWith({
        sourceType: 'number',
        sourceValue: 1234,
        operator: 'contains',
        staticValue: '99',
      }),
    ).toBe(false);
  });

  it('still answers 为空 / 不为空 without a value on the right', () => {
    expect(matchWith({ sourceType: 'number', sourceValue: '', operator: 'empty' })).toBe(true);
    expect(matchWith({ sourceType: 'number', sourceValue: 0, operator: 'not_empty' })).toBe(true);
    expect(matchWith({ sourceType: 'checkbox', sourceValue: [], operator: 'empty' })).toBe(true);
  });
});

describe('applySelectDataFillRulesFromDetails', () => {
  const nameItem = fieldItem({ field_id: 'src-name', code: 'name', display_path: '客户名称' });
  const byId = new Map([['src-name', nameItem]]);
  const byPath = new Map([['客户名称', nameItem]]);
  const dialogFields = [{ key: 'title', schemaFieldId: 'title-id' }];
  const mappingRules = [
    {
      id: 'fill-1',
      sourceFieldId: 'src-name',
      sourceDisplayPath: '客户名称',
      sourceType: 'input_text',
      targetFieldId: 'title-id',
      targetFieldLabel: '标题',
    },
  ];

  it('keeps single-select fill behavior unchanged', () => {
    const single = applySelectDataFillRules({
      detail: { root_values: { name: '甲公司' }, subform_values: {} },
      mappingRulesRaw: mappingRules,
      fieldById: byId,
      fieldByPath: byPath,
      dialogFields,
    });
    const fromDetails = applySelectDataFillRulesFromDetails({
      details: [{ root_values: { name: '甲公司' }, subform_values: {} }],
      mappingRulesRaw: mappingRules,
      fieldById: byId,
      fieldByPath: byPath,
      dialogFields,
    });
    expect(fromDetails).toEqual(single);
  });

  it('merges fill updates from all selected details in multi-select', () => {
    const merged = applySelectDataFillRulesFromDetails({
      details: [
        { root_values: { name: '甲公司' }, subform_values: {} },
        { root_values: { name: '乙公司' }, subform_values: {} },
      ],
      mappingRulesRaw: mappingRules,
      fieldById: byId,
      fieldByPath: byPath,
      dialogFields,
    });
    expect(merged.title).toBe('甲公司、乙公司');
  });
});

describe('applySelectDataFillRules inside subform row', () => {
  const nameItem = fieldItem({ field_id: 'src-name', code: 'name', display_path: '产品名称' });
  const byId = new Map([['src-name', nameItem]]);
  const byPath = new Map([['产品名称', nameItem]]);
  const dialogFields = [
    { id: 'col-name', type: 'input_text', containerType: 'subform', parentId: 'sf1' },
    { id: 'root-title', type: 'input_text', containerType: 'root', parentId: null },
  ];
  const mappingRules = [
    {
      id: 'fill-1',
      sourceFieldId: 'src-name',
      sourceDisplayPath: '产品名称',
      sourceType: 'input_text',
      targetFieldId: 'col-name',
      targetFieldLabel: '子表单.产品名称',
    },
  ];
  const detail = { root_values: { name: '甲产品' }, subform_values: {} };

  it('writes sibling column value for the current row instead of replacing the whole table', () => {
    const updates = applySelectDataFillRules({
      detail,
      mappingRulesRaw: mappingRules,
      fieldById: byId,
      fieldByPath: byPath,
      dialogFields,
      ownerSubformKey: 'sf1',
    });
    expect(updates).toEqual({ 'col-name': '甲产品' });
  });

  it('ignores targets outside the owning subform', () => {
    const updates = applySelectDataFillRules({
      detail,
      mappingRulesRaw: [{ ...mappingRules[0], targetFieldId: 'root-title' }],
      fieldById: byId,
      fieldByPath: byPath,
      dialogFields,
      ownerSubformKey: 'sf1',
    });
    expect(updates).toEqual({});
  });

  it('ignores multi-row source fields when filling a single row', () => {
    const lineItem = fieldItem({
      field_id: 'src-line',
      code: 'line_name',
      display_path: '明细.名称',
      subform_field_id: 'remote_sf',
    });
    const updates = applySelectDataFillRules({
      detail: { root_values: {}, subform_values: { remote_sf: [{ line_name: '行1' }] } },
      mappingRulesRaw: [
        { ...mappingRules[0], sourceFieldId: 'src-line', sourceDisplayPath: '明细.名称' },
      ],
      fieldById: new Map([['src-line', lineItem]]),
      fieldByPath: new Map([['明细.名称', lineItem]]),
      dialogFields,
      ownerSubformKey: 'sf1',
    });
    expect(updates).toEqual({});
  });

  it('keeps whole-table fill when select data sits on the main form', () => {
    const lineItem = fieldItem({
      field_id: 'src-line',
      code: 'line_name',
      display_path: '明细.名称',
      subform_field_id: 'remote_sf',
    });
    const updates = applySelectDataFillRules({
      detail: { root_values: {}, subform_values: { remote_sf: [{ line_name: '行1' }] } },
      mappingRulesRaw: [
        { ...mappingRules[0], sourceFieldId: 'src-line', sourceDisplayPath: '明细.名称' },
      ],
      fieldById: new Map([['src-line', lineItem]]),
      fieldByPath: new Map([['明细.名称', lineItem]]),
      dialogFields,
    });
    expect(updates).toEqual({ sf1: [{ 'col-name': '行1' }] });
  });
});
