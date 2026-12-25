import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  getFormDesignerDisplayFields,
  getFormInstanceDetail,
  getFormInstancePage,
  queryFormInstances,
} from '@/service/api/form-designer';
import { evaluateFormula } from '@/views/basic-settings/data-factory/utils/cleanNodePreview';
import type { FieldSchema } from '../types/schema';
import {
  applyDefaultFormulasToRuntimeModel,
  buildSubformColumnRefLabel,
  listDefaultFormulaCandidateFields,
  maskUnsafeFormulaFieldRefs,
} from './default-value-formula-runtime';
import {
  RUNTIME_LINKAGE_DEBOUNCE_MS,
  applyCustomDefaultsToModel,
  applyDefaultLinkagesToDialogModel,
  applyDefaultLinkagesToRuntimeModel,
  buildRuntimeLinkageDependencySignature,
  resolveCustomDefaultFromDialogField,
  resolveCustomDefaultFromField,
  resolveDefaultCurrentTimeFromField,
} from './default-value-runtime-utils';

vi.mock('@/views/basic-settings/data-factory/utils/cleanNodePreview', () => ({
  evaluateFormula: vi.fn(),
}));

vi.mock('./default-value-formula-runtime', async (importOriginal) => {
  const actual = await importOriginal<typeof import('./default-value-formula-runtime')>();
  return {
    ...actual,
    applyDefaultFormulasToDialogModel: vi.fn(),
  };
});

vi.mock('@/service/api/form-designer', () => ({
  getFormDesignerDisplayFields: vi.fn(),
  getFormInstanceDetail: vi.fn(),
  getFormInstancePage: vi.fn(),
  queryFormInstances: vi.fn(),
}));

const mockedEvaluateFormula = vi.mocked(evaluateFormula);

const mockedGetFormDesignerDisplayFields = vi.mocked(getFormDesignerDisplayFields);
const mockedGetFormInstancePage = vi.mocked(getFormInstancePage);
const mockedGetFormInstanceDetail = vi.mocked(getFormInstanceDetail);

function makeDateTimeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'field_date_time',
    label: '日期时间',
    type: 'date_time',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      format: 'YYYY-MM-DD',
      defaultCurrentTime: true,
    },
    children: [],
    ...overrides,
  };
}

function makeCustomTextField(
  id: string,
  defaultValue: string,
  overrides: Partial<FieldSchema> = {},
): FieldSchema {
  return {
    id,
    label: id,
    type: 'input_text',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      defaultMode: 'custom',
      defaultValue,
    },
    children: [],
    ...overrides,
  };
}

describe('resolveDefaultCurrentTimeFromField', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-07-20T13:18:45'));
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('returns formatted current time when defaultCurrentTime is enabled', () => {
    const field = makeDateTimeField();

    expect(resolveDefaultCurrentTimeFromField(field)).toBe('2026-07-20');
  });

  it('respects datetime format tokens', () => {
    const field = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD HH:mm:ss',
        defaultCurrentTime: true,
      },
    });

    expect(resolveDefaultCurrentTimeFromField(field)).toBe('2026-07-20 13:18:45');
  });

  it('skips when defaultCurrentTime is disabled', () => {
    const field = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: false,
      },
    });

    expect(resolveDefaultCurrentTimeFromField(field)).toBeUndefined();
  });

  it('skips when default mode is formula or linkage', () => {
    const formulaField = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: true,
        defaultMode: 'formula',
      },
    });
    const linkageField = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: true,
        defaultMode: 'linkage',
      },
    });

    expect(resolveDefaultCurrentTimeFromField(formulaField)).toBeUndefined();
    expect(resolveDefaultCurrentTimeFromField(linkageField)).toBeUndefined();
  });
});

describe('applyCustomDefaultsToModel defaultCurrentTime', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-07-20T08:30:00'));
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('writes current time into model for date_time fields', () => {
    const field = makeDateTimeField({
      readonly: true,
      specialSettings: {
        format: 'YYYY-MM-DD HH:mm',
        defaultCurrentTime: true,
      },
    });
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([field], model);

    expect(model[field.id]).toBe('2026-07-20 08:30');
  });

  it('prefers defaultCurrentTime over a leftover custom date', () => {
    const field = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: true,
        defaultMode: 'custom',
        defaultValue: '2025-01-01',
      },
    });
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([field], model);

    expect(model[field.id]).toBe('2026-07-20');
  });

  it('uses the custom date when defaultCurrentTime is off', () => {
    const field = makeDateTimeField({
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: false,
        defaultMode: 'custom',
        defaultValue: '2025-01-01',
      },
    });
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([field], model);

    expect(model[field.id]).toBe('2025-01-01');
  });
});

describe('applyCustomDefaultsToModel custom defaults', () => {
  it('fills custom default on create with empty model', () => {
    const field = makeCustomTextField('field_name', '测试');
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([field], model);

    expect(model[field.id]).toBe('测试');
  });

  it('fills only missing fields on edit with partial model', () => {
    const nameField = makeCustomTextField('field_name', '新值');
    const ageField = makeCustomTextField('field_age', '18');
    ageField.type = 'number';
    ageField.specialSettings = {
      defaultMode: 'custom',
      defaultValue: 18,
    };
    const model: Record<string, unknown> = {
      field_name: '已有值',
    };

    applyCustomDefaultsToModel([nameField, ageField], model);

    expect(model).toEqual({
      field_name: '已有值',
      field_age: 18,
    });
  });

  it('does not overwrite existing model values', () => {
    const ageField = makeCustomTextField('field_age', '20');
    ageField.type = 'number';
    ageField.specialSettings = {
      defaultMode: 'custom',
      defaultValue: 20,
    };
    const model: Record<string, unknown> = {
      field_age: 30,
    };

    applyCustomDefaultsToModel([ageField], model);

    expect(model.field_age).toBe(30);
  });

  it('applies custom defaults inside tabs children', () => {
    const tabsField: FieldSchema = {
      id: 'field_tabs',
      label: '标签页',
      type: 'tabs',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [makeCustomTextField('field_name', '标签内默认')],
    };
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([tabsField], model);

    expect(model.field_name).toBe('标签内默认');
  });

  it('does not apply custom defaults to subform fields', () => {
    const subformField: FieldSchema = {
      id: 'field_subform',
      label: '子表',
      type: 'subform',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'custom',
        defaultValue: '不应写入',
        defaultRows: 2,
      },
      children: [makeCustomTextField('field_child', '子字段默认')],
    };
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([subformField], model);

    expect(model.field_subform).toBeUndefined();
    expect(model.field_child).toBeUndefined();
  });

  it('fills column custom defaults into existing subform rows without overwriting', () => {
    const subformField: FieldSchema = {
      id: 'field_subform',
      label: '子表',
      type: 'subform',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [makeCustomTextField('field_child', '22222')],
    };
    const model: Record<string, unknown> = {
      field_subform: [{ field_child: '' }, { field_child: '已填' }, {}],
    };

    applyCustomDefaultsToModel([subformField], model);

    expect(model.field_subform).toEqual([
      { field_child: '22222' },
      { field_child: '已填' },
      { field_child: '22222' },
    ]);
    // 列默认值只进行内，不应写到主表层
    expect(model.field_child).toBeUndefined();
  });
});

function makeChoiceDefaultField(input: {
  id?: string;
  type: FieldSchema['type'];
  defaultValue: unknown;
  options: Array<{ label: string; value?: string }>;
  defaultMode?: string;
  extraSettings?: Record<string, unknown>;
}): FieldSchema {
  return {
    id: input.id ?? 'field_choice',
    label: '选项',
    type: input.type,
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      defaultMode: input.defaultMode ?? 'custom',
      defaultValue: input.defaultValue,
      options: input.options,
      ...input.extraSettings,
    },
    children: [],
  };
}

describe('applyCustomDefaultsToModel choice defaults', () => {
  const liveOptions = [{ label: '选项2', value: '选项2' }];
  const renamedOptions = [{ label: '华东区', value: '选项1' }, { label: '选项2' }];

  it('writes only choice defaults that still match a stored option value', () => {
    const checkbox = makeChoiceDefaultField({
      id: 'field_checkbox',
      type: 'checkbox',
      defaultValue: ['选项1', '选项2'],
      options: liveOptions,
    });
    const multi = makeChoiceDefaultField({
      id: 'field_multi',
      type: 'multi_select',
      defaultValue: '选项1,选项2',
      options: [{ label: '选项2' }],
    });
    const radio = makeChoiceDefaultField({
      id: 'field_radio',
      type: 'radio',
      defaultValue: '选项1',
      options: liveOptions,
    });
    const select = makeChoiceDefaultField({
      id: 'field_select',
      type: 'select',
      defaultValue: '选项2',
      options: renamedOptions,
    });
    const renamed = makeChoiceDefaultField({
      id: 'field_renamed',
      type: 'checkbox',
      defaultValue: ['选项1'],
      options: renamedOptions,
    });
    const labelOnly = makeChoiceDefaultField({
      id: 'field_label',
      type: 'checkbox',
      defaultValue: ['华东区'],
      options: renamedOptions,
    });
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([checkbox, multi, radio, select, renamed, labelOnly], model);

    expect(model).toEqual({
      field_checkbox: ['选项2'],
      field_multi: ['选项2'],
      field_select: '选项2',
      field_renamed: ['选项1'],
    });
    expect(resolveCustomDefaultFromField(checkbox)).toEqual(['选项2']);
    expect(
      resolveCustomDefaultFromDialogField({
        type: 'checkbox',
        specialSettings: checkbox.specialSettings,
      }),
    ).toEqual(['选项2']);
    expect(resolveCustomDefaultFromField(radio)).toBe('');
  });

  it('applies the same filter inside tabs and subform rows', () => {
    const column = makeChoiceDefaultField({
      id: 'field_column',
      type: 'checkbox',
      defaultValue: ['选项1', '选项2'],
      options: liveOptions,
    });
    const tabField = makeChoiceDefaultField({
      id: 'field_tab_choice',
      type: 'multi_select',
      defaultValue: ['选项1', '选项2'],
      options: liveOptions,
    });
    const subformField: FieldSchema = {
      id: 'field_subform',
      label: '子表',
      type: 'subform',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [column],
    };
    const tabsField: FieldSchema = {
      id: 'field_tabs',
      label: '标签页',
      type: 'tabs',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [tabField, subformField],
    };
    const model: Record<string, unknown> = {
      field_subform: [{ field_column: [] }, { field_column: ['选项1'] }, {}],
    };

    applyCustomDefaultsToModel([tabsField], model);

    expect(model.field_tab_choice).toEqual(['选项2']);
    expect(model.field_subform).toEqual([
      { field_column: ['选项2'] },
      { field_column: ['选项1'] },
      { field_column: ['选项2'] },
    ]);
  });

  it('does not overwrite an existing retired answer or apply formula and linkage defaults', () => {
    const historical = makeChoiceDefaultField({
      id: 'field_history',
      type: 'checkbox',
      defaultValue: ['选项2'],
      options: liveOptions,
    });
    const formula = makeChoiceDefaultField({
      id: 'field_formula',
      type: 'checkbox',
      defaultValue: ['选项1'],
      options: liveOptions,
      defaultMode: 'formula',
      extraSettings: { defaultFormulaText: 'LEN([名称])' },
    });
    const linkage = makeChoiceDefaultField({
      id: 'field_linkage',
      type: 'select',
      defaultValue: '选项2',
      options: liveOptions,
      defaultMode: 'linkage',
      extraSettings: {
        defaultLinkage: {
          sourceFormName: '客户',
          sourceSystemId: 1,
          sourceColumnId: 2,
          sourceFieldId: 'name',
          sourceDisplayPath: '名称',
          filterMatchMode: 'all',
          filters: [],
        },
      },
    });
    const amount = makeCustomTextField('field_amount', '8');
    amount.type = 'number';
    amount.specialSettings = { defaultMode: 'custom', defaultValue: 8 };
    const model: Record<string, unknown> = {
      field_history: ['选项1'],
    };

    applyCustomDefaultsToModel([historical, formula, linkage, amount], model);

    expect(model).toEqual({
      field_history: ['选项1'],
      field_amount: 8,
    });
    expect(resolveCustomDefaultFromField(formula)).toBeUndefined();
    expect(resolveCustomDefaultFromField(linkage)).toBeUndefined();
  });
});

function makeLinkageTextField(id: string, overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id,
    label: id,
    type: 'input_text',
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
        sourceFormName: '客户表',
        sourceSystemId: 1,
        sourceColumnId: 2,
        sourceDefinitionId: 10,
        filterMatchMode: 'all',
        filters: [],
        sourceFieldId: 'source_contact',
        sourceDisplayPath: '联系人',
      },
    },
    children: [],
    ...overrides,
  };
}

function mockLinkageApi(contactValue: string): void {
  mockedGetFormDesignerDisplayFields.mockResolvedValue({
    definition_id: 10,
    items: [
      {
        field_id: 'source_contact',
        code: 'contact',
        label: '联系人',
        type: 'input_text',
        selectable: true,
      },
    ],
  });
  mockedGetFormInstancePage.mockResolvedValue({
    items: [
      {
        index_id: 1,
        mongo_instance_id: 'mongo_1',
        definition_id: 10,
        status: 'active',
        created_by: 'u1',
        created_at: '2026-01-01',
        updated_at: '2026-01-01',
        root_values: { contact: contactValue },
      },
    ],
    total: 1,
  });
  mockedGetFormInstanceDetail.mockResolvedValue({
    index_id: 1,
    mongo_instance_id: 'mongo_1',
    definition_id: 10,
    status: 'active',
    created_by: 'u1',
    created_at: '2026-01-01',
    updated_at: '2026-01-01',
    root_values: { contact: contactValue },
    subform_values: {},
  });
}

/** 源字段落在子表列上：列表接口不含子表值，只能逐条取详情 */
function mockLinkageSubformApi(contactValue: string): void {
  mockedGetFormDesignerDisplayFields.mockResolvedValue({
    definition_id: 10,
    items: [
      {
        field_id: 'source_child_contact',
        code: 'child_contact',
        label: '联系人',
        type: 'input_text',
        selectable: true,
        subform_field_id: 'source_subform',
        display_path: '子表.联系人',
      },
    ],
  } as unknown as Awaited<ReturnType<typeof getFormDesignerDisplayFields>>);
  mockedGetFormInstancePage.mockResolvedValue({
    items: [
      {
        index_id: 1,
        mongo_instance_id: 'mongo_1',
        definition_id: 10,
        status: 'active',
        created_by: 'u1',
        created_at: '2026-01-01',
        updated_at: '2026-01-01',
        root_values: {},
      },
    ],
    total: 1,
  } as unknown as Awaited<ReturnType<typeof getFormInstancePage>>);
  mockedGetFormInstanceDetail.mockResolvedValue({
    index_id: 1,
    mongo_instance_id: 'mongo_1',
    definition_id: 10,
    status: 'active',
    created_by: 'u1',
    created_at: '2026-01-01',
    updated_at: '2026-01-01',
    root_values: {},
    subform_values: { source_subform: [{ child_contact: contactValue }] },
  } as unknown as Awaited<ReturnType<typeof getFormInstanceDetail>>);
}

/** 子表列「编码v」按同行「商品名v」去源表单取「产品编码」 */
function makeSubformWithLinkageColumn(): FieldSchema {
  const nameColumn = makeCustomTextField('field_child_name', '', {
    label: '商品名v',
    specialSettings: {},
  });
  const codeColumn = makeLinkageTextField('field_child_code', {
    label: '编码v',
    specialSettings: {
      defaultMode: 'linkage',
      defaultLinkage: {
        sourceFormName: '商品检测二',
        sourceSystemId: 3,
        sourceColumnId: 6,
        sourceDefinitionId: 15,
        filterMatchMode: 'all',
        filters: [
          {
            id: 'f1',
            sourceFieldId: 'source_name',
            sourceDisplayPath: '商品名称',
            operator: 'eq',
            valueType: 'form_field',
            targetFieldId: 'field_child_name',
            staticValue: '',
          },
        ],
        sourceFieldId: 'source_code',
        sourceDisplayPath: '产品编码',
      },
    },
  });

  return {
    id: 'field_subform',
    label: '子表单v',
    type: 'subform',
    span: '1/1',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: { defaultRows: 1 },
    children: [nameColumn, codeColumn],
  };
}

function mockLinkageRowApi(): void {
  mockedGetFormDesignerDisplayFields.mockResolvedValue({
    definition_id: 15,
    items: [
      {
        field_id: 'source_name',
        code: 'name',
        label: '商品名称',
        type: 'input_text',
        selectable: true,
        display_path: '商品名称',
      },
      {
        field_id: 'source_code',
        code: 'code',
        label: '产品编码',
        type: 'input_text',
        selectable: true,
        display_path: '产品编码',
      },
    ],
  } as unknown as Awaited<ReturnType<typeof getFormDesignerDisplayFields>>);
  mockedGetFormInstancePage.mockResolvedValue({
    items: [
      {
        index_id: 1,
        mongo_instance_id: 'mongo_6',
        definition_id: 15,
        status: 'active',
        created_by: 'u1',
        created_at: '2026-01-01',
        updated_at: '2026-01-01',
        root_values: { name: '测试6', code: 'CODE-6' },
      },
      {
        index_id: 2,
        mongo_instance_id: 'mongo_5',
        definition_id: 15,
        status: 'active',
        created_by: 'u1',
        created_at: '2026-01-01',
        updated_at: '2026-01-01',
        root_values: { name: '测试5', code: 'CODE-5' },
      },
    ],
    total: 2,
  } as unknown as Awaited<ReturnType<typeof getFormInstancePage>>);
}

describe('applyDefaultLinkagesToRuntimeModel', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('writes linkage default into model[field.id]', async () => {
    mockLinkageApi('张三');
    const field = makeLinkageTextField('field_contact');
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel([field], model);

    expect(model.field_contact).toBe('张三');
    expect(model).not.toHaveProperty('key');
  });

  it('applies linkage defaults inside tabs children', async () => {
    mockLinkageApi('标签页联系人');
    const tabsField: FieldSchema = {
      id: 'field_tabs',
      label: '标签页',
      type: 'tabs',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [makeLinkageTextField('field_tab_contact')],
    };
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel([tabsField], model);

    expect(model.field_tab_contact).toBe('标签页联系人');
  });

  it('uses field.id keys and never writes field.key', async () => {
    mockLinkageApi('联动值');
    const field = makeLinkageTextField('field_linkage_target');
    const model: Record<string, unknown> = { field_customer: '客户A' };

    await applyDefaultLinkagesToRuntimeModel([field], model);

    expect(Object.keys(model)).toEqual(['field_customer', 'field_linkage_target']);
    expect(model.field_linkage_target).toBe('联动值');
  });

  it('runs custom defaults before linkage defaults on create', async () => {
    mockLinkageApi('联动联系人');
    const customField = makeCustomTextField('field_name', '自定义姓名');
    const linkageField = makeLinkageTextField('field_contact');
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([customField, linkageField], model);
    await applyDefaultLinkagesToRuntimeModel([customField, linkageField], model);

    expect(model.field_name).toBe('自定义姓名');
    expect(model.field_contact).toBe('联动联系人');
  });

  it('never writes subform column values at root level and stays idle without rows', async () => {
    mockLinkageApi('不应写入');
    const subformField = makeSubformWithLinkageColumn();
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel([subformField], model);

    expect(model.field_subform).toBeUndefined();
    expect(model.field_child_code).toBeUndefined();
    expect(mockedGetFormDesignerDisplayFields).not.toHaveBeenCalled();
  });

  it('applies linkage per subform row using same-row columns as filter values', async () => {
    mockLinkageRowApi();
    const subformField = makeSubformWithLinkageColumn();
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_name: '测试6' }, { field_child_name: '测试5' }],
    };

    await applyDefaultLinkagesToRuntimeModel([subformField], model);

    const rows = model.field_subform as Record<string, unknown>[];
    expect(rows[0]?.field_child_code).toBe('CODE-6');
    expect(rows[1]?.field_child_code).toBe('CODE-5');
    // 多行共用一次取数，否则行数一多就回到请求爆炸
    expect(mockedGetFormDesignerDisplayFields).toHaveBeenCalledTimes(1);
    expect(mockedGetFormInstancePage).toHaveBeenCalledTimes(1);
  });

  it('clears a subform column when no source record matches that row', async () => {
    mockLinkageRowApi();
    const subformField = makeSubformWithLinkageColumn();
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_name: '不存在的商品', field_child_code: 'OLD' }],
    };

    await applyDefaultLinkagesToRuntimeModel([subformField], model);

    const row = (model.field_subform as Record<string, unknown>[])[0];
    expect(row?.field_child_code).toBe('');
    expect(row?.field_child_name).toBe('不存在的商品');
  });

  it('skips per-record detail requests when the linkage only reads root fields', async () => {
    // 列表接口已带 root_values，逐条取详情会让一次联动发出几十个请求，填值明显变慢
    mockLinkageApi('张三');
    const field = makeLinkageTextField('field_contact');
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel([field], model);

    expect(model.field_contact).toBe('张三');
    expect(mockedGetFormDesignerDisplayFields).toHaveBeenCalledTimes(1);
    expect(mockedGetFormInstancePage).toHaveBeenCalledTimes(1);
    expect(mockedGetFormInstanceDetail).not.toHaveBeenCalled();
  });

  it('still fetches details when the linkage reads a subform column', async () => {
    mockLinkageSubformApi('子表联系人');
    const field = makeLinkageTextField('field_contact', {
      specialSettings: {
        defaultMode: 'linkage',
        defaultLinkage: {
          sourceFormName: '客户表',
          sourceSystemId: 1,
          sourceColumnId: 2,
          sourceDefinitionId: 10,
          filterMatchMode: 'all',
          filters: [],
          sourceFieldId: 'source_child_contact',
          sourceDisplayPath: '子表.联系人',
        },
      },
    });
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel([field], model);

    expect(model.field_contact).toBe('子表联系人');
    expect(mockedGetFormInstanceDetail).toHaveBeenCalledTimes(1);
  });

  it('requests the source form only once for several linkage fields', async () => {
    mockLinkageApi('张三');
    const fields = [
      makeLinkageTextField('field_contact_a'),
      makeLinkageTextField('field_contact_b'),
    ];
    const model: Record<string, unknown> = {};

    await applyDefaultLinkagesToRuntimeModel(fields, model);

    expect(model.field_contact_a).toBe('张三');
    expect(model.field_contact_b).toBe('张三');
    expect(mockedGetFormDesignerDisplayFields).toHaveBeenCalledTimes(1);
    expect(mockedGetFormInstancePage).toHaveBeenCalledTimes(1);
  });
});

function makeQueryTextField(): FieldSchema {
  return makeCustomTextField('field_text', '', {
    label: '单行文本01',
    specialSettings: {},
  });
}

function makeFilteredNumberLinkageField(): FieldSchema {
  return makeLinkageTextField('field_num', {
    label: '数字01',
    type: 'number',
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
  });
}

function mockFilteredNumberApi(num: unknown, text = 'duohangwenben'): void {
  mockedGetFormDesignerDisplayFields.mockResolvedValue({
    definition_id: 10,
    items: [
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
    ],
  } as unknown as Awaited<ReturnType<typeof getFormDesignerDisplayFields>>);
  mockedGetFormInstancePage.mockResolvedValue({
    items: [
      {
        index_id: 1,
        mongo_instance_id: 'mongo_num',
        definition_id: 10,
        status: 'active',
        created_by: 'u1',
        created_at: '2026-01-01',
        updated_at: '2026-01-01',
        root_values: { text, num },
      },
    ],
    total: 1,
  } as unknown as Awaited<ReturnType<typeof getFormInstancePage>>);
}

describe('linkage clears the previous value only after a successful query', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('clears a matched number when the next query has no record, then fills it again', async () => {
    mockFilteredNumberApi(1102);
    const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];
    const other = makeCustomTextField('field_other', '保留');
    const model: Record<string, unknown> = {
      field_text: 'duohangwenben',
      field_num: '',
      field_other: '保留',
    };

    await applyDefaultLinkagesToRuntimeModel([...fields, other], model);
    expect(model.field_num).toBe(1102);

    model.field_text = 'duohangwenben22';
    await applyDefaultLinkagesToRuntimeModel([...fields, other], model);
    expect(model.field_num).toBe('');
    expect(model.field_other).toBe('保留');

    model.field_text = 'duohangwenben';
    await applyDefaultLinkagesToRuntimeModel([...fields, other], model);
    expect(model.field_num).toBe(1102);
  });

  it('clears the target when the matched source field is empty and still writes numeric 0', async () => {
    const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];
    const model: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };

    mockFilteredNumberApi(null);
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(model.field_num).toBe('');

    mockFilteredNumberApi(0);
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(model.field_num).toBe(0);
  });

  it('keeps the saved value when the linkage config cannot be queried', async () => {
    const field = makeFilteredNumberLinkageField();
    field.specialSettings = {
      defaultMode: 'linkage',
      defaultLinkage: {
        sourceFormName: '',
        sourceSystemId: 0,
        sourceColumnId: 0,
        sourceDefinitionId: null,
        filterMatchMode: 'all',
        filters: [],
        sourceFieldId: '',
        sourceDisplayPath: '',
      },
    };
    const model: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };

    await applyDefaultLinkagesToRuntimeModel([makeQueryTextField(), field], model);

    expect(model.field_num).toBe(1102);
    expect(mockedGetFormDesignerDisplayFields).not.toHaveBeenCalled();
  });

  it('keeps the saved value when the source field is missing or the request fails', async () => {
    const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];
    const missingSource: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
    mockedGetFormDesignerDisplayFields.mockResolvedValue({
      definition_id: 10,
      items: [
        {
          field_id: 'source_text',
          code: 'text',
          label: '单行文本',
          type: 'input_text',
          selectable: true,
          display_path: '单行文本',
        },
      ],
    } as unknown as Awaited<ReturnType<typeof getFormDesignerDisplayFields>>);

    await applyDefaultLinkagesToRuntimeModel(fields, missingSource);
    expect(missingSource.field_num).toBe(1102);

    const failed: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
    mockedGetFormInstancePage.mockRejectedValue(new Error('network'));
    mockFilteredNumberApi(1102);
    mockedGetFormInstancePage.mockRejectedValue(new Error('network'));

    await expect(applyDefaultLinkagesToRuntimeModel(fields, failed)).rejects.toThrow('network');
    expect(failed.field_num).toBe(1102);
  });

  it('clears only the linkage field inside tabs', async () => {
    mockFilteredNumberApi(1102);
    const tabsField: FieldSchema = {
      id: 'field_tabs',
      label: '标签页',
      type: 'tabs',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [makeQueryTextField(), makeFilteredNumberLinkageField()],
    };
    const model: Record<string, unknown> = {
      field_text: 'duohangwenben22',
      field_num: 1102,
      field_outside: '不动',
    };

    await applyDefaultLinkagesToRuntimeModel([tabsField], model);

    expect(model.field_num).toBe('');
    expect(model.field_outside).toBe('不动');
  });

  it('clears only the unmatched subform row', async () => {
    mockFilteredNumberApi(1102);
    const numberColumn = makeFilteredNumberLinkageField();
    const textColumn = makeQueryTextField();
    const subform: FieldSchema = {
      id: 'field_subform',
      label: '子表',
      type: 'subform',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [textColumn, numberColumn],
    };
    const model: Record<string, unknown> = {
      field_subform: [
        { field_text: 'duohangwenben', field_num: '', field_note: '第一行' },
        { field_text: 'duohangwenben22', field_num: 1102, field_note: '第二行' },
      ],
    };

    await applyDefaultLinkagesToRuntimeModel([subform], model);

    const rows = model.field_subform as Record<string, unknown>[];
    expect(rows[0]?.field_num).toBe(1102);
    expect(rows[0]?.field_note).toBe('第一行');
    expect(rows[1]?.field_num).toBe('');
    expect(rows[1]?.field_text).toBe('duohangwenben22');
    expect(rows[1]?.field_note).toBe('第二行');
  });

  it('clears the dialog model when the shared linkage entry has no match', async () => {
    mockFilteredNumberApi(1102);
    const numberField = makeFilteredNumberLinkageField();
    const dialogFields = [
      {
        key: 'field_text',
        schemaFieldId: 'field_text',
        type: 'input_text',
        specialSettings: {},
      },
      {
        key: 'field_num',
        schemaFieldId: 'field_num',
        type: 'number',
        specialSettings: numberField.specialSettings,
      },
    ];
    const model: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };

    await applyDefaultLinkagesToDialogModel({ dialogFields, model });

    expect(model.field_num).toBe('');
    expect(model.field_text).toBe('duohangwenben22');
  });

  it('does not apply an older request after the filter text has changed', async () => {
    mockFilteredNumberApi(9999);
    let resolvePage: ((value: unknown) => void) | undefined;
    mockedGetFormInstancePage.mockReturnValue(
      new Promise((resolve) => {
        resolvePage = resolve;
      }),
    );
    const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];
    const model: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
    const pending = applyDefaultLinkagesToRuntimeModel(fields, model);

    await vi.waitFor(() => expect(mockedGetFormInstancePage).toHaveBeenCalled());
    model.field_text = 'duohangwenben22';
    resolvePage?.({
      items: [
        {
          index_id: 1,
          mongo_instance_id: 'mongo_num',
          definition_id: 10,
          status: 'active',
          created_by: 'u1',
          created_at: '2026-01-01',
          updated_at: '2026-01-01',
          root_values: { text: 'duohangwenben', num: 9999 },
        },
      ],
      total: 1,
    });
    await pending;
    expect(model.field_num).toBe(1102);

    mockFilteredNumberApi(1102);
    model.field_text = 'duohangwenben';
    let resolveSlow: ((value: unknown) => void) | undefined;
    mockedGetFormInstancePage.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveSlow = resolve;
        }),
    );
    mockedGetFormInstancePage.mockClear();
    const slow = applyDefaultLinkagesToRuntimeModel(fields, model);
    await vi.waitFor(() => expect(mockedGetFormInstancePage).toHaveBeenCalledTimes(1));
    model.field_text = 'duohangwenben22';
    const latest = applyDefaultLinkagesToRuntimeModel(fields, model);
    await latest;
    expect(model.field_num).toBe('');
    resolveSlow?.({
      items: [
        {
          index_id: 1,
          mongo_instance_id: 'mongo_old',
          definition_id: 10,
          status: 'active',
          created_by: 'u1',
          created_at: '2026-01-01',
          updated_at: '2026-01-01',
          root_values: { text: 'duohangwenben', num: 9999 },
        },
      ],
      total: 1,
    });
    await slow;
    expect(model.field_num).toBe('');
  });
});

describe('buildRuntimeLinkageDependencySignature', () => {
  /** 过滤条件引用当前表单的「商品编码a」，联动读取源表单字段 */
  function makeFilteredLinkageField(): FieldSchema {
    return makeLinkageTextField('field_contact', {
      specialSettings: {
        defaultMode: 'linkage',
        defaultLinkage: {
          sourceFormName: '客户表',
          sourceSystemId: 1,
          sourceColumnId: 2,
          sourceDefinitionId: 10,
          filterMatchMode: 'all',
          filters: [
            {
              id: 'f1',
              sourceFieldId: 'source_code',
              sourceDisplayPath: '产品编码',
              operator: 'eq',
              valueType: 'form_field',
              targetFieldId: 'field_code_a',
              staticValue: '',
            },
          ],
          sourceFieldId: 'source_contact',
          sourceDisplayPath: '联系人',
        },
      },
    });
  }

  it('keeps the signature stable when unrelated fields change', () => {
    const fields = [makeFilteredLinkageField()];
    const before = buildRuntimeLinkageDependencySignature(fields, {
      field_code_a: 'test3',
      field_other: 'a',
    });
    const after = buildRuntimeLinkageDependencySignature(fields, {
      field_code_a: 'test3',
      field_other: 'b',
    });

    expect(after).toBe(before);
  });

  it('changes the signature when a referenced field changes', () => {
    const fields = [makeFilteredLinkageField()];
    const before = buildRuntimeLinkageDependencySignature(fields, { field_code_a: 'test3' });
    const after = buildRuntimeLinkageDependencySignature(fields, { field_code_a: 'test4' });

    expect(after).not.toBe(before);
  });

  it('changes the signature when the linkage target is cleared by hand', () => {
    const fields = [makeFilteredLinkageField()];
    const filled = buildRuntimeLinkageDependencySignature(fields, {
      field_code_a: 'test3',
      field_contact: '测试3',
    });
    const cleared = buildRuntimeLinkageDependencySignature(fields, {
      field_code_a: 'test3',
      field_contact: '',
    });

    expect(cleared).not.toBe(filled);
  });

  it('returns an empty signature when no field uses linkage', () => {
    expect(
      buildRuntimeLinkageDependencySignature([makeCustomTextField('field_note', '')], {}),
    ).toBe('');
  });
});

describe('runtime linkage debounce contract', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('waits 200ms before executing debounced linkage refresh', async () => {
    expect(RUNTIME_LINKAGE_DEBOUNCE_MS).toBe(200);

    const refresh = vi.fn(async () => {});
    let timer: ReturnType<typeof setTimeout> | null = null;
    const schedule = () => {
      if (timer) clearTimeout(timer);
      timer = setTimeout(() => {
        timer = null;
        refresh().catch(() => {});
      }, RUNTIME_LINKAGE_DEBOUNCE_MS);
    };

    schedule();
    schedule();
    expect(refresh).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(199);
    expect(refresh).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    expect(refresh).toHaveBeenCalledTimes(1);
  });
});

function makeFormulaNumberField(input: {
  id: string;
  label: string;
  formulaText: string;
  overrides?: Partial<FieldSchema>;
}): FieldSchema {
  const { id, label, formulaText, overrides = {} } = input;
  return {
    id,
    label,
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
      defaultMode: 'formula',
      defaultFormulaText: formulaText,
    },
    children: [],
    ...overrides,
  };
}

function mockMultiplyFormulaEval(): void {
  mockedEvaluateFormula.mockImplementation((formula, row) => {
    if (String(formula).includes('数量') && String(formula).includes('单价')) {
      const qty = Number(row['数量'] ?? row.field_qty ?? 0);
      const price = Number(row['单价'] ?? row.field_price ?? 0);
      return qty * price;
    }
    return undefined;
  });
}

describe('applyDefaultFormulasToRuntimeModel', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockMultiplyFormulaEval();
  });

  it('writes default formula result into model[field.id]', () => {
    const qtyField = makeCustomTextField('field_qty', '10');
    qtyField.label = '数量';
    qtyField.type = 'number';
    qtyField.specialSettings = { defaultMode: 'custom', defaultValue: 10 };
    const priceField = makeCustomTextField('field_price', '5');
    priceField.label = '单价';
    priceField.type = 'number';
    priceField.specialSettings = { defaultMode: 'custom', defaultValue: 5 };
    const amountField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const model: Record<string, unknown> = {};

    applyCustomDefaultsToModel([qtyField, priceField], model);
    applyDefaultFormulasToRuntimeModel([qtyField, priceField, amountField], model);

    expect(model.field_amount).toBe(50);
    expect(model).not.toHaveProperty('key');
  });

  it('does not write model[field.key]', () => {
    const amountField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const model: Record<string, unknown> = { field_qty: 2, field_price: 3 };

    applyDefaultFormulasToRuntimeModel([amountField], model);

    expect(Object.keys(model)).toEqual(['field_qty', 'field_price', 'field_amount']);
  });

  it('uses defaultFormulaText (not formulaText) when defaultMode is formula', () => {
    const productField = makeCustomTextField('field_product_name', '1111333444');
    productField.label = '商品名称';
    const lenField = makeFormulaNumberField({
      id: 'field_name_len',
      label: '名称长度',
      formulaText: 'LEN([商品名称])',
      overrides: {
        specialSettings: {
          defaultMode: 'formula',
          formulaText: 'LEN({商品名称})',
          defaultFormulaText: 'LEN([商品名称])',
        },
      },
    });
    mockedEvaluateFormula.mockImplementation((formula, row) => {
      if (String(formula).includes('LEN([商品名称])')) {
        return String(row['商品名称'] ?? '').length;
      }
      return undefined;
    });
    const model: Record<string, unknown> = { field_product_name: '1111333444' };

    applyDefaultFormulasToRuntimeModel([productField, lenField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'LEN([商品名称])',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_name_len).toBe(10);
  });

  it('computes a legacy formula that only exists in formulaText', () => {
    // 独立公式入口下线后，历史配置仍留在 formulaText，无需重存表单就该照旧参与求值
    const productField = makeCustomTextField('field_product_name', '1111333444');
    productField.label = '商品名称';
    const lenField = makeFormulaNumberField({
      id: 'field_name_len',
      label: '名称长度',
      formulaText: '',
      overrides: {
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: '',
          formulaText: 'LEN({商品名称})',
        },
      },
    });
    mockedEvaluateFormula.mockImplementation((formula, row) => {
      if (String(formula).includes('LEN([商品名称])')) {
        return String(row['商品名称'] ?? '').length;
      }
      return undefined;
    });
    const model: Record<string, unknown> = { field_product_name: '1111333444' };

    applyDefaultFormulasToRuntimeModel([productField, lenField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'LEN([商品名称])',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_name_len).toBe(10);
  });

  it('applies default formula inside tabs children', () => {
    const qtyField = makeCustomTextField('field_qty', '10');
    qtyField.label = '数量';
    qtyField.type = 'number';
    qtyField.specialSettings = { defaultMode: 'custom', defaultValue: 4 };
    const tabsField: FieldSchema = {
      id: 'field_tabs',
      label: '标签页',
      type: 'tabs',
      span: '1/1',
      spanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [
        makeFormulaNumberField({
          id: 'field_tab_amount',
          label: '金额',
          formulaText: '[数量] * 2',
        }),
      ],
    };
    mockedEvaluateFormula.mockReturnValue(8);
    const model: Record<string, unknown> = { field_qty: 4 };

    applyDefaultFormulasToRuntimeModel([qtyField, tabsField], model);

    expect(model.field_tab_amount).toBe(8);
  });

  it('does not overwrite existing model values on edit', () => {
    const amountField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const model: Record<string, unknown> = {
      field_qty: 20,
      field_price: 5,
      field_amount: 100,
    };

    applyDefaultFormulasToRuntimeModel([amountField], model);

    expect(model.field_amount).toBe(100);
    expect(mockedEvaluateFormula).not.toHaveBeenCalled();
  });

  it('recalculates default formula when recalculate is true even if current value is 0', () => {
    const productField = makeCustomTextField('field_product_name', '111');
    productField.label = '商品名称';
    const lenField = makeFormulaNumberField({
      id: 'field_name_len',
      label: '名称长度',
      formulaText: 'LEN([商品名称])',
    });
    mockedEvaluateFormula.mockImplementation((formula, row) => {
      if (String(formula).includes('LEN([商品名称])')) {
        return String(row['商品名称'] ?? '').length;
      }
      return undefined;
    });
    const model: Record<string, unknown> = {
      field_product_name: '111',
      field_name_len: 0,
    };

    applyDefaultFormulasToRuntimeModel([productField, lenField], model, { recalculate: true });

    expect(model.field_name_len).toBe(3);
  });

  it('runs create init in order custom then formula then linkage', async () => {
    mockLinkageApi('联动联系人');
    mockMultiplyFormulaEval();

    const qtyField = makeCustomTextField('field_qty', '10');
    qtyField.label = '数量';
    qtyField.type = 'number';
    qtyField.specialSettings = { defaultMode: 'custom', defaultValue: 10 };
    const amountField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const linkageField = makeLinkageTextField('field_contact');
    const model: Record<string, unknown> = { field_price: 5 };

    applyCustomDefaultsToModel([qtyField, amountField, linkageField], model);
    applyDefaultFormulasToRuntimeModel([qtyField, amountField, linkageField], model);
    await applyDefaultLinkagesToRuntimeModel([qtyField, amountField, linkageField], model);

    expect(model.field_qty).toBe(10);
    expect(model.field_amount).toBe(50);
    expect(model.field_contact).toBe('联动联系人');
  });

  it('fills missing formula fields on edit while keeping existing values', () => {
    mockMultiplyFormulaEval();
    const qtyField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const model: Record<string, unknown> = {
      field_qty: 20,
      field_price: 5,
      field_amount: 100,
    };

    applyDefaultFormulasToRuntimeModel([qtyField], model);
    expect(model.field_amount).toBe(100);

    const missingField = makeFormulaNumberField({
      id: 'field_tax',
      label: '税额',
      formulaText: '[数量] * 0.1',
    });
    mockedEvaluateFormula.mockReturnValue(2);
    model.field_tax = undefined;
    applyDefaultFormulasToRuntimeModel([missingField], model);

    expect(model.field_tax).toBe(2);
  });

  it('computes subform column formula per row from same-row columns', () => {
    const subformField = makeSubformWithAmountColumn();
    const model: Record<string, unknown> = {
      field_subform: [
        { field_child_qty: 5, field_child_price: 2.6 },
        { field_child_qty: 3, field_child_price: 4 },
      ],
    };

    applyDefaultFormulasToRuntimeModel([subformField], model);

    const rows = model.field_subform as Record<string, unknown>[];
    expect(rows[0]?.field_child_amount).toBe(13);
    expect(rows[1]?.field_child_amount).toBe(12);
  });

  it('computes subform column formula written with qualified same-subform refs', () => {
    // 公式编辑器给同子表的列也加了「子表名-列名」前缀，行内求值要能按限定名取到当前行的值
    const subformField = makeSubformWithAmountColumn();
    subformField.children[2]!.specialSettings = {
      defaultMode: 'formula',
      defaultFormulaText: '[子表-数量] * [子表-单价]',
    };
    // 限定名含短横线会被掩码成占位符，故按公式里实际出现的引用名去求值行取值
    mockedEvaluateFormula.mockImplementation((formula, row) => {
      const refs = [...String(formula).matchAll(/\[([^\]]+)\]/g)].map((match) => match[1] ?? '');
      if (refs.length !== 2) return undefined;
      return refs.reduce((acc, ref) => acc * Number(row[ref] ?? 0), 1);
    });
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_qty: 5, field_child_price: 2.6 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField], model);

    expect((model.field_subform as Record<string, unknown>[])[0]?.field_child_amount).toBe(13);
  });

  it('lets subform row formula read root fields', () => {
    const priceField = makeCustomTextField('field_price', '5');
    priceField.label = '单价';
    priceField.type = 'number';
    const subformField = makeSubformWithAmountColumn({ dropPriceColumn: true });
    const model: Record<string, unknown> = {
      field_price: 5,
      field_subform: [{ field_child_qty: 4 }],
    };

    applyDefaultFormulasToRuntimeModel([priceField, subformField], model);

    const rows = model.field_subform as Record<string, unknown>[];
    expect(rows[0]?.field_child_amount).toBe(20);
  });

  it('keeps existing subform cell values when not recalculating', () => {
    const subformField = makeSubformWithAmountColumn();
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_qty: 5, field_child_price: 2, field_child_amount: 99 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField], model);
    expect((model.field_subform as Record<string, unknown>[])[0]?.field_child_amount).toBe(99);

    applyDefaultFormulasToRuntimeModel([subformField], model, { recalculate: true });
    expect((model.field_subform as Record<string, unknown>[])[0]?.field_child_amount).toBe(10);
  });

  it('leaves formula cell empty when the row has no referenced values', () => {
    const subformField = makeSubformWithAmountColumn();
    const model: Record<string, unknown> = { field_subform: [{}] };

    applyDefaultFormulasToRuntimeModel([subformField], model, { recalculate: true });

    expect(
      (model.field_subform as Record<string, unknown>[])[0]?.field_child_amount,
    ).toBeUndefined();
    expect(mockedEvaluateFormula).not.toHaveBeenCalled();
  });

  it('clears a stale formula cell when referenced values are cleared', () => {
    const subformField = makeSubformWithAmountColumn();
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_qty: '', field_child_price: null, field_child_amount: 13 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField], model, { recalculate: true });

    expect((model.field_subform as Record<string, unknown>[])[0]?.field_child_amount).toBe('');
  });

  it('strips float noise from formula results', () => {
    mockedEvaluateFormula.mockReturnValue(10.799999999999999);
    const amountField = makeFormulaNumberField({
      id: 'field_amount',
      label: '金额',
      formulaText: '[数量] * [单价]',
    });
    const model: Record<string, unknown> = { field_qty: 6, field_price: 1.8 };

    applyDefaultFormulasToRuntimeModel([amountField], model);

    expect(model.field_amount).toBe(10.8);
  });

  it('expands qualified subform column refs inside aggregates', () => {
    mockedEvaluateFormula.mockReturnValue(58.64);
    const subformField = makeSubformWithAmountColumn();
    const totalField = makeFormulaNumberField({
      id: 'field_sales_total',
      label: '销售总价',
      formulaText: 'SUM([子表-总价])',
    });
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_amount: 10.8 }, { field_child_amount: 47.84 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField, totalField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'SUM(10.8,47.84)',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_sales_total).toBe(58.64);
  });

  it('still expands legacy dotted subform column refs inside aggregates', () => {
    mockedEvaluateFormula.mockReturnValue(58.64);
    const subformField = makeSubformWithAmountColumn();
    const totalField = makeFormulaNumberField({
      id: 'field_sales_total',
      label: '销售总价',
      formulaText: 'SUM([子表.总价])',
    });
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_amount: 10.8 }, { field_child_amount: 47.84 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField, totalField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'SUM(10.8,47.84)',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_sales_total).toBe(58.64);
  });

  it('expands subform column refs into per-row args inside aggregates', () => {
    mockedEvaluateFormula.mockReturnValue(58.64);
    const subformField = makeSubformWithAmountColumn();
    const totalField = makeFormulaNumberField({
      id: 'field_sales_total',
      label: '销售总价',
      formulaText: 'SUM([总价])',
    });
    const model: Record<string, unknown> = {
      field_subform: [
        { field_child_amount: 10.8 },
        { field_child_amount: 47.84 },
        { field_child_amount: '' },
      ],
    };

    applyDefaultFormulasToRuntimeModel([subformField, totalField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'SUM(10.8,47.84)',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_sales_total).toBe(58.64);
  });

  it('expands subform amounts inside LARGE and SMALL while keeping the rank', () => {
    mockedEvaluateFormula.mockReturnValue(8);
    const subformField = makeSubformWithAmountColumn();
    const secondLarge = makeFormulaNumberField({
      id: 'field_second_large',
      label: '第二大',
      formulaText: 'LARGE([子表-总价], 2)',
    });
    const secondSmall = makeFormulaNumberField({
      id: 'field_second_small',
      label: '第二小',
      formulaText: 'SMALL([总价], 2)',
    });
    const model: Record<string, unknown> = {
      field_subform: [
        { field_child_amount: -2 },
        { field_child_amount: 8 },
        { field_child_amount: 8 },
        { field_child_amount: '' },
      ],
    };

    applyDefaultFormulasToRuntimeModel([subformField, secondLarge, secondSmall], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'LARGE(-2,8,8,2)',
      expect.any(Object),
      expect.any(Object),
    );
    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'SMALL(-2,8,8,2)',
      expect.any(Object),
      expect.any(Object),
    );
    expect(model.field_second_large).toBe(8);
    expect(model.field_second_small).toBe(8);
  });

  it('keeps aggregate args untouched when a root field owns the same label', () => {
    mockedEvaluateFormula.mockReturnValue(5);
    const rootAmountField = makeCustomTextField('field_root_total', '5');
    rootAmountField.label = '总价';
    rootAmountField.type = 'number';
    const subformField = makeSubformWithAmountColumn();
    const totalField = makeFormulaNumberField({
      id: 'field_sales_total',
      label: '销售总价',
      formulaText: 'SUM([总价])',
    });
    const model: Record<string, unknown> = {
      field_root_total: 5,
      field_subform: [{ field_child_amount: 10.8 }],
    };

    applyDefaultFormulasToRuntimeModel([rootAmountField, subformField, totalField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      'SUM([总价])',
      expect.any(Object),
      expect.any(Object),
    );
  });

  it('does not expand subform column refs outside aggregates', () => {
    mockedEvaluateFormula.mockReturnValue(0);
    const subformField = makeSubformWithAmountColumn();
    const totalField = makeFormulaNumberField({
      id: 'field_sales_total',
      label: '销售总价',
      formulaText: '[总价] * 2',
    });
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_amount: 10.8 }, { field_child_amount: 47.84 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField, totalField], model);

    expect(mockedEvaluateFormula).toHaveBeenCalledWith(
      '[总价] * 2',
      expect.any(Object),
      expect.any(Object),
    );
  });

  it('ignores subform columns without a formula default', () => {
    const subformField = makeSubformWithAmountColumn();
    subformField.children[2]!.specialSettings = { defaultMode: 'none' };
    const model: Record<string, unknown> = {
      field_subform: [{ field_child_qty: 5, field_child_price: 2 }],
    };

    applyDefaultFormulasToRuntimeModel([subformField], model);

    expect(
      (model.field_subform as Record<string, unknown>[])[0]?.field_child_amount,
    ).toBeUndefined();
    expect(mockedEvaluateFormula).not.toHaveBeenCalled();
  });
});

describe('buildSubformColumnRefLabel', () => {
  it('joins subform and column with a hyphen', () => {
    expect(buildSubformColumnRefLabel('销售子表单', '总价')).toBe('销售子表单-总价');
  });
});

describe('maskUnsafeFormulaFieldRefs', () => {
  const firstToken = '__DVFREF0__';
  const secondToken = '__DVFREF1__';

  it('replaces refs whose label carries operator chars and re-registers their values', () => {
    const evalRow = { '不含税销售价格/元': 100, 税率: 0.13 };

    const masked = maskUnsafeFormulaFieldRefs('[不含税销售价格/元]*(1+[税率])', evalRow);

    expect(masked.formulaText).toBe(`[${firstToken}]*(1+[税率])`);
    expect(masked.evalRow[firstToken]).toBe(100);
    expect(masked.evalRow['税率']).toBe(0.13);
  });

  it('reuses one token when the same label appears twice', () => {
    const masked = maskUnsafeFormulaFieldRefs('[成本/元]+[成本/元]', { '成本/元': 7 });

    expect(masked.formulaText).toBe(`[${firstToken}]+[${firstToken}]`);
    expect(masked.evalRow[firstToken]).toBe(7);
  });

  it('masks labels carrying commas, parentheses and quotes', () => {
    const masked = maskUnsafeFormulaFieldRefs('[金额(含税)]+[备注,附言]', {
      '金额(含税)': 3,
      '备注,附言': 4,
    });

    expect(masked.formulaText).toBe(`[${firstToken}]+[${secondToken}]`);
    expect(masked.evalRow[firstToken]).toBe(3);
    expect(masked.evalRow[secondToken]).toBe(4);
  });

  it('leaves plain labels untouched so existing formulas keep their original text', () => {
    const evalRow = { 数量: 2, 单价: 5 };

    const masked = maskUnsafeFormulaFieldRefs('PRODUCT([数量],[单价])', evalRow);

    expect(masked.formulaText).toBe('PRODUCT([数量],[单价])');
    expect(masked.evalRow).toBe(evalRow);
  });
});

describe('listDefaultFormulaCandidateFields', () => {
  it('marks subform columns with their owning subform when target is a root field', () => {
    const rootField = makeCustomTextField('field_sales_total', '');
    rootField.label = '销售总价';
    const subformField = makeSubformWithAmountColumn();

    const candidates = listDefaultFormulaCandidateFields(
      [rootField, subformField],
      'field_sales_total',
    );

    expect(
      candidates.map((item) => [item.field.label, item.subformLabel, item.sameSubform] as const),
    ).toStrictEqual([
      ['数量', '子表', false],
      ['单价', '子表', false],
      ['总价', '子表', false],
    ]);
  });

  it('still qualifies same-subform columns and hides other subforms when target is a column', () => {
    const rootField = makeCustomTextField('field_root_note', '');
    rootField.label = '备注';
    const subformField = makeSubformWithAmountColumn();
    const otherSubform: FieldSchema = {
      ...makeSubformWithAmountColumn({ dropPriceColumn: true }),
      id: 'field_other_subform',
      label: '其它子表',
      children: [makeSubformColumn('field_other_qty', '其它数量')],
    };

    const candidates = listDefaultFormulaCandidateFields(
      [rootField, subformField, otherSubform],
      'field_child_amount',
    );

    expect(
      candidates.map((item) => [item.field.label, item.subformLabel, item.sameSubform] as const),
    ).toStrictEqual([
      ['备注', '', false],
      ['数量', '子表', true],
      ['单价', '子表', true],
    ]);
  });
});

function makeSubformColumn(id: string, label: string): FieldSchema {
  return {
    id,
    label,
    type: 'number',
    span: '1/4',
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

function makeSubformWithAmountColumn(options?: { dropPriceColumn?: boolean }): FieldSchema {
  const columns: FieldSchema[] = [makeSubformColumn('field_child_qty', '数量')];
  if (!options?.dropPriceColumn) columns.push(makeSubformColumn('field_child_price', '单价'));
  columns.push(
    makeFormulaNumberField({
      id: 'field_child_amount',
      label: '总价',
      formulaText: '[数量] * [单价]',
      overrides: { span: '1/4' },
    }),
  );

  return {
    id: 'field_subform',
    label: '子表',
    type: 'subform',
    span: 'full',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: { defaultRows: 1 },
    children: columns,
  };
}

describe('linkage asks the server when the source form has more than one page', () => {
  const page = (total: number) =>
    mockedGetFormInstancePage.mockResolvedValue({
      items: [{ mongo_instance_id: 'm1', root_values: { text: '别的', num: 1 } }],
      pagination: { page: 1, per_page: 100, total, last_page: Math.ceil(total / 100) },
    } as unknown as Awaited<ReturnType<typeof getFormInstancePage>>);
  const answer = (items: unknown[]) =>
    vi
      .mocked(queryFormInstances)
      .mockResolvedValue({ items } as unknown as Awaited<ReturnType<typeof queryFormInstances>>);
  const fields = [makeQueryTextField(), makeFilteredNumberLinkageField()];

  beforeEach(() => {
    vi.clearAllMocks();
    mockFilteredNumberApi(1);
  });

  it('fills the record found beyond the first page', async () => {
    page(5000);
    answer([{ root_values: { num: 42 }, subform_values: {} }]);
    const model: Record<string, unknown> = { field_text: '老数据', field_num: '' };
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(model.field_num).toBe(42);
    expect(vi.mocked(queryFormInstances).mock.calls[0]![0]).toMatchObject({
      definition_id: 10,
      per_page: 1,
      sort_field: '',
      field_ids: ['num'],
      filters: [{ fieldId: 'text', operator: 'eq', value: ['老数据'] }],
    });
  });

  it('clears on no match, keeps on failure, and skips the query when not needed', async () => {
    page(5000);
    answer([]);
    const model: Record<string, unknown> = { field_text: '没有', field_num: 7 };
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(model.field_num).toBe('');

    vi.mocked(queryFormInstances).mockRejectedValue(new Error('403'));
    model.field_num = 7;
    await applyDefaultLinkagesToRuntimeModel(fields, model).catch(() => undefined);
    expect(model.field_num).toBe(7);

    vi.mocked(queryFormInstances).mockClear();
    model.field_text = '别的';
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(model.field_num).toBe(1);
    page(1);
    model.field_text = '没有';
    await applyDefaultLinkagesToRuntimeModel(fields, model);
    expect(queryFormInstances).not.toHaveBeenCalled();
  });
});
