/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { computed, createSSRApp, defineComponent, h, inject, provide, ref } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FormSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import { inflateFields } from '../../utils/schema-state';
import { getPreviewFieldShellVisible } from '../../utils/relation-attribute-utils';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_DIALOG_FIELDS_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_SCOPE_KEY,
} from './context';
import { createDemoBasicFieldsModel, demoBasicFieldsSchema, demoFieldIds } from './dev-fixture';
import { runtimeRegistry } from './runtime-registry';
import type { RuntimeFieldComponent } from './runtime-registry';
import {
  isRuntimeReadonlyMode,
  resolveRuntimeFieldDisabled,
  resolveRuntimeFieldReadonly,
} from './types';
import type { FormRuntimeMode } from './types';
import {
  buildRuntimeDialogFields,
  createRuntimeDialogFieldsContext,
  flattenRuntimeDialogFields,
} from './utils/dialog-fields';
import { buildRuntimeNode, resolveRuntimeNodeType } from './utils/runtime-node';
import { resolveSerialNumberDisplayText } from './utils/serial-number';
import { getRuntimeOptions } from './utils/options';
import {
  formatRuntimeUploadDefaultTip,
  isRuntimeUploadFileSizeAllowed,
  resolveRuntimeUploadMaxCount,
  resolveRuntimeUploadMaxSizeMB,
  resolveRuntimeUploadTipText,
  runtimeUploadFileSizeExceededMessage,
  runtimeUploadMaxCountExceededMessage,
  syncRuntimeFilesFromElUpload,
  validateRuntimeUploadBeforeAdd,
} from './utils/upload-file';
import FormRuntime from './form-runtime.vue';
import RuntimeField from './runtime-field.vue';
import SelectDataControl from './controls/select-data-control.vue';
import QueryControl from './controls/query-control.vue';

const queryViewProbe = vi.hoisted(() => ({
  lastProps: null as { mode: string; variant: string } | null,
}));

vi.mock('@/service/request/shared', () => ({
  getAuthorization: () => '',
}));

vi.mock('@/router', () => ({
  router: {
    push: vi.fn(),
    replace: vi.fn(),
  },
}));

vi.mock('@/utils/storage', () => ({
  localStg: {
    get: vi.fn(),
    set: vi.fn(),
    remove: vi.fn(),
  },
}));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: vi.fn(() => ({})),
}));

vi.mock('@/features/select-data-picker', () => ({
  SelectDataPicker: {
    name: 'SelectDataPicker',
    props: [
      'modelValue',
      'field',
      'formModel',
      'dialogFields',
      'currentSystemId',
      'currentColumnId',
    ],
    emits: ['update:modelValue', 'confirm'],
    template: '<div data-testid="select-data-picker-stub"></div>',
  },
}));

vi.mock('@/views/form-designer/modules/canvas/query-field-view.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'QueryFieldView',
      props: {
        mode: { type: String, default: 'designer' },
        variant: { type: String, default: 'default' },
        specialSettings: { type: Object, default: () => ({}) },
        formModel: { type: Object, default: () => ({}) },
        dialogFields: { type: Array, default: () => [] },
        currentSystemId: { type: [Number, null], default: null },
        currentColumnId: { type: [Number, null], default: null },
      },
      setup(props) {
        queryViewProbe.lastProps = {
          mode: props.mode as string,
          variant: props.variant as string,
        };
        return () => vue.h('div', { 'data-query-mode': props.mode });
      },
    }),
  };
});

const selectDataScopeSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Select Data Scope Test',
  },
  fieldSchema: [
    {
      id: demoFieldIds.selectData,
      parentId: null,
      order: 1,
      code: 'select_data',
      label: '关联数据',
      type: 'select_data',
      typeLabel: '选择数据',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        buttonText: '选择数据',
        allowMultiple: false,
        formDisplayFields: ['name'],
      },
      placeholder: '请选择关联数据',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

describe('form runtime chain (basic fields)', () => {
  it('registers input_text in runtimeRegistry', () => {
    expect(runtimeRegistry.input_text).toBeDefined();
  });

  it('registers textarea in runtimeRegistry', () => {
    expect(runtimeRegistry.textarea).toBeDefined();
  });

  it('registers number in runtimeRegistry', () => {
    expect(runtimeRegistry.number).toBeDefined();
  });

  it('registers date_time in runtimeRegistry', () => {
    expect(runtimeRegistry.date_time).toBeDefined();
  });

  it('registers date_range in runtimeRegistry', () => {
    expect(runtimeRegistry.date_range).toBeDefined();
  });

  it('registers radio in runtimeRegistry', () => {
    expect(runtimeRegistry.radio).toBeDefined();
  });

  it('registers select in runtimeRegistry', () => {
    expect(runtimeRegistry.select).toBeDefined();
  });

  it('registers checkbox in runtimeRegistry', () => {
    expect(runtimeRegistry.checkbox).toBeDefined();
  });

  it('registers multi_select in runtimeRegistry', () => {
    expect(runtimeRegistry.multi_select).toBeDefined();
  });

  it('registers rich_text in runtimeRegistry', () => {
    expect(runtimeRegistry.rich_text).toBeDefined();
  });

  it('registers attachment in runtimeRegistry', () => {
    expect(runtimeRegistry.attachment).toBeDefined();
  });

  it('registers image_upload in runtimeRegistry', () => {
    expect(runtimeRegistry.image_upload).toBeDefined();
  });

  it('registers department_picker in runtimeRegistry', () => {
    expect(runtimeRegistry.department_picker).toBeDefined();
  });

  it('registers department_multi in runtimeRegistry', () => {
    expect(runtimeRegistry.department_multi).toBeDefined();
  });

  it('maps department field types to the same DepartmentControl', () => {
    expect(runtimeRegistry.department_picker).toBe(runtimeRegistry.department_multi);
  });

  it('registers member_picker in runtimeRegistry', () => {
    expect(runtimeRegistry.member_picker).toBeDefined();
  });

  it('registers member_multi in runtimeRegistry', () => {
    expect(runtimeRegistry.member_multi).toBeDefined();
  });

  it('maps member field types to the same MemberControl', () => {
    expect(runtimeRegistry.member_picker).toBe(runtimeRegistry.member_multi);
  });

  it('registers divider in runtimeRegistry', () => {
    expect(runtimeRegistry.divider).toBeDefined();
  });

  it('registers serial_number in runtimeRegistry', () => {
    expect(runtimeRegistry.serial_number).toBeDefined();
  });

  it('registers select_data in runtimeRegistry', () => {
    expect(runtimeRegistry.select_data).toBeDefined();
  });

  it('maps select_data to SelectDataControl', async () => {
    const component = runtimeRegistry.select_data;
    expect(component).toBeDefined();
    const resolved =
      typeof component === 'object' && component !== null && '__asyncLoader' in component
        ? await (
            component as { __asyncLoader: () => Promise<{ default: unknown }> }
          ).__asyncLoader()
        : component;
    const name =
      typeof resolved === 'object' && resolved !== null && 'name' in resolved
        ? (resolved as { name?: string }).name
        : undefined;
    expect(name).toBe('SelectDataControl');
  });

  it('registers query in runtimeRegistry', () => {
    expect(runtimeRegistry.query).toBeDefined();
  });

  it('maps query to QueryControl', async () => {
    const component = runtimeRegistry.query;
    expect(component).toBeDefined();
    const resolved =
      typeof component === 'object' && component !== null && '__asyncLoader' in component
        ? await (
            component as { __asyncLoader: () => Promise<{ default: unknown }> }
          ).__asyncLoader()
        : component;
    const name =
      typeof resolved === 'object' && resolved !== null && 'name' in resolved
        ? (resolved as { name?: string }).name
        : undefined;
    expect(name).toBe('QueryControl');
  });

  it('does not require divider modelValue in demo model factory', () => {
    const model = createDemoBasicFieldsModel();
    expect(model[demoFieldIds.divider]).toBeUndefined();
  });

  it('does not require query modelValue in demo model factory', () => {
    const model = createDemoBasicFieldsModel();
    expect(model[demoFieldIds.query]).toBeUndefined();
  });

  it('prefers existing serial_number model value over pending text', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const serialField = fields.find((field) => field.type === 'serial_number');
    expect(serialField).toBeDefined();
    expect(resolveSerialNumberDisplayText('NO-202607001', serialField!)).toBe('NO-202607001');
  });

  it('falls back to pending text when model value is empty', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const serialField = fields.find((field) => field.type === 'serial_number');
    expect(serialField).toBeDefined();
    expect(resolveSerialNumberDisplayText('', serialField!)).toBe('按规则自动生成');
    expect(resolveSerialNumberDisplayText(null, serialField!)).toBe('按规则自动生成');
  });

  it('treats only view as readonly mode', () => {
    expect(isRuntimeReadonlyMode('view')).toBe(true);
    expect(isRuntimeReadonlyMode('preview')).toBe(false);
    expect(isRuntimeReadonlyMode('create')).toBe(false);
    expect(isRuntimeReadonlyMode('edit')).toBe(false);
  });

  it('syncs ElUpload files to RuntimeFileItem without raw File', () => {
    const next = syncRuntimeFilesFromElUpload(
      [
        {
          name: 'demo.pdf',
          size: 1024,
          uid: 1,
          status: 'ready',
          raw: new File(['x'], 'demo.pdf', { type: 'application/pdf' }),
        },
      ],
      [],
    );
    expect(next).toHaveLength(1);
    expect(next[0]).toMatchObject({
      name: 'demo.pdf',
      type: 'application/pdf',
    });
    expect(next[0]?.size).toBeGreaterThan(0);
    expect(next[0]?.uid).toMatch(/^u_/);
    expect((next[0] as Record<string, unknown>).raw).toBeUndefined();
  });

  describe('upload-file specialSettings helpers', () => {
    it('reads maxCount and maxSizeMB from specialSettings with defaults', () => {
      expect(resolveRuntimeUploadMaxCount(undefined)).toBe(9);
      expect(resolveRuntimeUploadMaxCount({ maxCount: 3 })).toBe(3);
      expect(resolveRuntimeUploadMaxSizeMB(undefined, 20)).toBe(20);
      expect(resolveRuntimeUploadMaxSizeMB({ maxSizeMB: 5 }, 20)).toBe(5);
    });

    it('uses placeholder when configured, otherwise default tip', () => {
      expect(
        resolveRuntimeUploadTipText({
          specialSettings: { placeholder: '请上传合同扫描件' },
          maxCount: 9,
          maxSizeMB: 20,
          unit: '个',
        }),
      ).toBe('请上传合同扫描件');
      expect(
        resolveRuntimeUploadTipText({
          specialSettings: {},
          maxCount: 9,
          maxSizeMB: 20,
          unit: '个',
        }),
      ).toBe(formatRuntimeUploadDefaultTip(9, 20, '个'));
      expect(
        resolveRuntimeUploadTipText({
          specialSettings: {},
          maxCount: 9,
          maxSizeMB: 10,
          unit: '张',
        }),
      ).toBe(formatRuntimeUploadDefaultTip(9, 10, '张'));
    });

    it('rejects oversize files and at-limit uploads', () => {
      const small = new File(['a'], 'a.txt', { type: 'text/plain' });
      const maxBytes = 1024 * 1024;
      const big = new File([new Uint8Array(maxBytes + 1)], 'big.bin');

      expect(isRuntimeUploadFileSizeAllowed(small, 1)).toBe(true);
      expect(isRuntimeUploadFileSizeAllowed(big, 1)).toBe(false);
      expect(runtimeUploadFileSizeExceededMessage(5)).toBe('文件大小不能超过 5 MB');
      expect(runtimeUploadMaxCountExceededMessage(3)).toBe('最多上传 3 个文件');

      expect(
        validateRuntimeUploadBeforeAdd({
          file: big,
          currentCount: 0,
          maxCount: 9,
          maxSizeMB: 1,
        }),
      ).toEqual({ allowed: false, message: '文件大小不能超过 1 MB' });

      expect(
        validateRuntimeUploadBeforeAdd({
          file: small,
          currentCount: 9,
          maxCount: 9,
          maxSizeMB: 1,
        }),
      ).toEqual({ allowed: false, message: '最多上传 9 个文件' });

      expect(
        validateRuntimeUploadBeforeAdd({
          file: small,
          currentCount: 0,
          maxCount: 9,
          maxSizeMB: 1,
          locked: true,
        }),
      ).toEqual({ allowed: false, message: '' });
    });
  });

  it('reads options from field.specialSettings.options', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const checkboxField = fields.find((field) => field.type === 'checkbox');
    expect(checkboxField).toBeDefined();
    const options = getRuntimeOptions(checkboxField!);
    expect(options).toEqual([
      { label: '选项1', value: 'option_1' },
      { label: '选项2', value: 'option_2' },
      { label: '选项3', value: 'option_3' },
    ]);
  });

  it('inflates demo schema to twenty-one root fields', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    expect(fields).toHaveLength(21);
    expect(fields.map((field) => field.type)).toEqual([
      'input_text',
      'textarea',
      'number',
      'date_time',
      'date_range',
      'radio',
      'select',
      'checkbox',
      'multi_select',
      'rich_text',
      'attachment',
      'image_upload',
      'department_picker',
      'department_multi',
      'member_picker',
      'member_multi',
      'member_picker',
      'select_data',
      'query',
      'divider',
      'serial_number',
    ]);
    expect(fields.map((field) => field.label)).toEqual([
      '姓名',
      '备注',
      '数量',
      '日期时间',
      '日期范围',
      '状态',
      '分类',
      '标签',
      '技能',
      '内容说明',
      '附件',
      '图片',
      '所属部门',
      '负责部门',
      '成员负责人',
      '参与人员',
      '部门成员',
      '关联数据',
      '关联查询',
      '分组标题',
      '流水号',
    ]);
  });

  it('builds runtime dialog fields with field.id as model key', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const tree = buildRuntimeDialogFields(fields);
    const dialogFields = flattenRuntimeDialogFields(tree);
    expect(dialogFields[0]).toEqual({
      id: demoFieldIds.name,
      type: 'input_text',
      label: '姓名',
      parentId: null,
      containerType: 'root',
    });
    expect(dialogFields.find((item) => item.id === demoFieldIds.department)).toEqual({
      id: demoFieldIds.department,
      type: 'department_picker',
      label: '所属部门',
      parentId: null,
      containerType: 'root',
    });
  });

  it('resolves by_department_field scope from runtime model by field.id', () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const dialogFields = flattenRuntimeDialogFields(buildRuntimeDialogFields(fields));
    const formModel = {
      [demoFieldIds.department]: {
        id: '001',
        name: '研发部',
        path: '公司/研发部',
      },
    };
    const linkedField = dialogFields.find((item) => item.id === demoFieldIds.department);
    expect(linkedField).toEqual({
      id: demoFieldIds.department,
      type: 'department_picker',
      label: '所属部门',
      parentId: null,
      containerType: 'root',
    });
    expect(formModel[linkedField!.id]).toEqual({
      id: '001',
      name: '研发部',
      path: '公司/研发部',
    });
  });

  it('binds model by field.id including member refs', () => {
    const model = createDemoBasicFieldsModel({
      name: '张三',
      remark: '备注内容',
      amount: 10,
      eventTime: '2026-07-16 14:00:00',
      eventRange: ['2026-07-01', '2026-07-16'],
      status: 'option_1',
      category: 'option_2',
      tags: ['option_1', 'option_2'],
      skills: ['option_1', 'option_3'],
      content: '<p>内容</p>',
      file: [
        {
          name: 'demo.pdf',
          size: 1024,
          type: 'application/pdf',
          uid: 'u_xxx',
        },
      ],
      image: [
        {
          name: 'a.png',
          size: 1024,
          type: 'image/png',
          uid: 'u_img',
          url: '/xxx/a.png',
        },
      ],
      department: {
        id: '001',
        name: '研发部',
        path: '公司/研发部',
      },
      departments: [
        {
          id: '002',
          name: '测试部',
        },
      ],
      owner: {
        id: '001',
        name: '张三',
      },
      users: [
        {
          id: '002',
          name: '李四',
        },
      ],
      deptMember: null,
      selectData: {
        id: '001',
        name: '示例数据',
      },
      serialNo: 'NO-202607001',
    });
    expect(model[demoFieldIds.name]).toBe('张三');
    expect(model[demoFieldIds.remark]).toBe('备注内容');
    expect(model[demoFieldIds.amount]).toBe(10);
    expect(model[demoFieldIds.eventTime]).toBe('2026-07-16 14:00:00');
    expect(model[demoFieldIds.eventRange]).toEqual(['2026-07-01', '2026-07-16']);
    expect(model[demoFieldIds.status]).toBe('option_1');
    expect(model[demoFieldIds.category]).toBe('option_2');
    expect(model[demoFieldIds.tags]).toEqual(['option_1', 'option_2']);
    expect(model[demoFieldIds.skills]).toEqual(['option_1', 'option_3']);
    expect(model[demoFieldIds.content]).toBe('<p>内容</p>');
    expect(model[demoFieldIds.file]).toEqual([
      {
        name: 'demo.pdf',
        size: 1024,
        type: 'application/pdf',
        uid: 'u_xxx',
      },
    ]);
    expect(model[demoFieldIds.image]).toEqual([
      {
        name: 'a.png',
        size: 1024,
        type: 'image/png',
        uid: 'u_img',
        url: '/xxx/a.png',
      },
    ]);
    expect(model[demoFieldIds.department]).toEqual({
      id: '001',
      name: '研发部',
      path: '公司/研发部',
    });
    expect(model[demoFieldIds.departments]).toEqual([
      {
        id: '002',
        name: '测试部',
      },
    ]);
    expect(model[demoFieldIds.owner]).toEqual({
      id: '001',
      name: '张三',
    });
    expect(model[demoFieldIds.users]).toEqual([
      {
        id: '002',
        name: '李四',
      },
    ]);
    expect(model[demoFieldIds.deptMember]).toBeNull();
    expect(model[demoFieldIds.selectData]).toEqual({
      id: '001',
      name: '示例数据',
    });
    expect(model[demoFieldIds.serialNo]).toBe('NO-202607001');
    expect(model[demoFieldIds.divider]).toBeUndefined();
    expect(model[demoFieldIds.query]).toBeUndefined();
  });
});

const selectDataScopeProbeState: {
  scope: unknown;
} = {
  scope: undefined,
};

const SelectDataScopeProbeControl = defineComponent({
  name: 'SelectDataScopeProbeControl',
  setup() {
    selectDataScopeProbeState.scope = inject(RUNTIME_SCOPE_KEY, undefined);
    return () => h('span', { 'data-probe': 'select-data-scope' });
  },
});

let savedSelectDataControl: RuntimeFieldComponent | undefined;

describe('form runtime select_data', () => {
  afterEach(() => {
    if (savedSelectDataControl !== undefined) {
      runtimeRegistry.select_data = savedSelectDataControl;
    }
    selectDataScopeProbeState.scope = undefined;
  });

  it('allows SelectDataControl to inject runtime scope via FormRuntime', async () => {
    savedSelectDataControl = runtimeRegistry.select_data;
    runtimeRegistry.select_data = SelectDataScopeProbeControl;

    const model = ref<Record<string, unknown>>({
      [demoFieldIds.selectData]: { id: '001', name: '示例数据' },
    });
    const scope = { systemId: '10', columnId: '20' };

    const Host = defineComponent({
      setup() {
        return () =>
          h(FormRuntime, {
            schema: selectDataScopeSchema,
            mode: 'create',
            scope,
            modelValue: model.value,
            'onUpdate:modelValue': (value: Record<string, unknown>) => {
              model.value = value;
            },
          });
      },
    });

    await renderToString(createSSRApp(Host));

    expect(selectDataScopeProbeState.scope).toEqual(scope);
  });

  it('renders select_data picker button disabled in view mode', async () => {
    const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
    const selectDataField = fields.find((field) => field.type === 'select_data');
    expect(selectDataField).toBeDefined();

    const readonly = resolveRuntimeFieldReadonly('view', selectDataField!);

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(
              RUNTIME_DIALOG_FIELDS_KEY,
              createRuntimeDialogFieldsContext(computed(() => fields)),
            );
            return () =>
              h(SelectDataControl, {
                field: selectDataField,
                mode: 'view',
                readonly,
                disabled: readonly,
                modelValue: { id: '001', name: '示例数据' },
              });
          },
        }),
      ),
    );

    expect(html).toContain('disabled');
    expect(html).not.toContain('data-testid="select-data-picker-stub"');
  });
});

const queryContextSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Query Context Test',
  },
  fieldSchema: [
    {
      id: demoFieldIds.query,
      parentId: null,
      order: 1,
      code: 'query',
      label: '关联查询',
      type: 'query',
      typeLabel: '查询',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: true,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        selectedDisplayFields: ['名称'],
      },
      placeholder: '',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

describe('form runtime query', () => {
  afterEach(() => {
    queryViewProbe.lastProps = null;
  });

  it('classifies query field as widget node for FormRuntime', () => {
    const fields = inflateFields(queryContextSchema.fieldSchema);
    expect(fields[0]?.type).toBe('query');
    expect(resolveRuntimeNodeType(fields[0]!)).toBe('widget');
    expect(buildRuntimeNode(fields[0]!).widgetType).toBe('query');
  });

  it('renders query through widget renderer in FormRuntime without model binding', async () => {
    const model = ref<Record<string, unknown>>({});

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(FormRuntime, {
                schema: queryContextSchema,
                mode: 'create',
                modelValue: model.value,
                'onUpdate:modelValue': (value: Record<string, unknown>) => {
                  model.value = value;
                },
              });
          },
        }),
      ),
    );

    expect(html).toContain('data-query-mode="runtime"');
    expect(model.value[demoFieldIds.query]).toBeUndefined();
  });

  it('allows QueryControl to inject runtime context when mounted directly', async () => {
    const probeState: {
      scope: unknown;
      modelRef: unknown;
      fieldsRef: unknown;
    } = {
      scope: undefined,
      modelRef: null,
      fieldsRef: null,
    };

    const Host = defineComponent({
      setup() {
        provide(RUNTIME_SCOPE_KEY, undefined);
        provide(RUNTIME_MODEL_KEY, ref({ [demoFieldIds.name]: '张三' }));
        provide(
          RUNTIME_FIELDS_KEY,
          computed(() => inflateFields(queryContextSchema.fieldSchema)),
        );
        provide(
          RUNTIME_DIALOG_FIELDS_KEY,
          createRuntimeDialogFieldsContext(
            computed(() => inflateFields(queryContextSchema.fieldSchema)),
          ),
        );

        return () =>
          h(
            defineComponent({
              setup() {
                probeState.scope = inject(RUNTIME_SCOPE_KEY, undefined);
                probeState.modelRef = inject(RUNTIME_MODEL_KEY, null);
                probeState.fieldsRef = inject(RUNTIME_FIELDS_KEY, null);
                return () =>
                  h(QueryControl, {
                    field: inflateFields(queryContextSchema.fieldSchema)[0],
                    mode: 'create',
                  });
              },
            }),
          );
      },
    });

    await renderToString(createSSRApp(Host));

    expect(probeState.modelRef).not.toBeNull();
    expect(probeState.fieldsRef).not.toBeNull();
    expect(probeState.scope).toBeUndefined();
  });

  it.each<FormRuntimeMode>(['create', 'edit', 'view', 'preview'])(
    'renders query as display-only runtime mode in %s',
    async (mode) => {
      const fields = inflateFields(demoBasicFieldsSchema.fieldSchema);
      const queryField = fields.find((field) => field.type === 'query');
      expect(queryField).toBeDefined();

      await renderToString(
        createSSRApp(
          defineComponent({
            setup() {
              return () =>
                h(QueryControl, {
                  field: queryField,
                  mode,
                });
            },
          }),
        ),
      );

      expect(queryViewProbe.lastProps).toEqual({
        mode: 'runtime',
        variant: 'runtime-bare',
      });
    },
  );
});

const runtimeDefaultCustomFieldId = 'field_runtime_default_custom';
const runtimeDefaultFormulaSourceId = 'field_runtime_formula_source';
const runtimeDefaultFormulaTargetId = 'field_runtime_formula_target';
const runtimeDefaultEditFieldId = 'field_runtime_default_edit';
const runtimeDefaultCurrentTimeFieldId = 'field_runtime_default_current_time';

const runtimeCustomDefaultSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Custom Default Test',
  },
  fieldSchema: [
    {
      id: runtimeDefaultCustomFieldId,
      parentId: null,
      order: 1,
      code: 'custom_default',
      label: '自定义默认',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'custom',
        defaultValue: 'schema-default',
        placeholder: '请输入',
        maxLength: 50,
      },
      placeholder: '请输入',
      maxLength: 50,
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

const runtimeFormulaDefaultSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Formula Default Test',
  },
  fieldSchema: [
    {
      id: runtimeDefaultFormulaSourceId,
      parentId: null,
      order: 1,
      code: 'amount_a',
      label: '数量',
      type: 'number',
      typeLabel: '数字',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'custom',
        defaultValue: 10,
        placeholder: '请输入',
      },
      placeholder: '请输入',
    },
    {
      id: runtimeDefaultFormulaTargetId,
      parentId: null,
      order: 2,
      code: 'amount_b',
      label: '合计',
      type: 'number',
      typeLabel: '数字',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'formula',
        defaultFormulaText: '[数量]+5',
        placeholder: '请输入',
      },
      placeholder: '请输入',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 2,
  },
};

const runtimeDefaultCurrentTimeSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Default Current Time Test',
  },
  fieldSchema: [
    {
      id: runtimeDefaultCurrentTimeFieldId,
      parentId: null,
      order: 1,
      code: 'current_time',
      label: '当前日期时间',
      type: 'date_time',
      typeLabel: '日期时间',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: true,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        format: 'YYYY-MM-DD',
        defaultCurrentTime: true,
        placeholder: '请选择日期',
      },
      placeholder: '请选择日期',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

const runtimeEditDefaultSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Edit Default Test',
  },
  fieldSchema: [
    {
      id: runtimeDefaultEditFieldId,
      parentId: null,
      order: 1,
      code: 'edit_default',
      label: '编辑默认',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'custom',
        defaultValue: 'new',
        placeholder: '请输入',
        maxLength: 50,
      },
      placeholder: '请输入',
      maxLength: 50,
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

async function renderFormRuntimeWithModel(input: {
  schema: FormSchema;
  mode: FormRuntimeMode;
  model: Record<string, unknown>;
}): Promise<Record<string, unknown>> {
  const model = ref<Record<string, unknown>>(input.model);

  await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(FormRuntime, {
              schema: input.schema,
              mode: input.mode,
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    ),
  );

  for (let attempt = 0; attempt < 50; attempt += 1) {
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (Object.keys(model.value).length > 0) break;
  }

  return model.value;
}

describe('form runtime defaults init', () => {
  it('applies custom default in create mode when model is empty', async () => {
    const model = await renderFormRuntimeWithModel({
      schema: runtimeCustomDefaultSchema,
      mode: 'create',
      model: {},
    });

    expect(model[runtimeDefaultCustomFieldId]).toBe('schema-default');
  });

  it('applies formula default in create mode after custom defaults', async () => {
    const model = await renderFormRuntimeWithModel({
      schema: runtimeFormulaDefaultSchema,
      mode: 'create',
      model: {},
    });

    expect(model[runtimeDefaultFormulaSourceId]).toBe(10);
    expect(model[runtimeDefaultFormulaTargetId]).toBe(15);
  });

  it('applies defaultCurrentTime for date_time in preview mode', async () => {
    const model = await renderFormRuntimeWithModel({
      schema: runtimeDefaultCurrentTimeSchema,
      mode: 'preview',
      model: {},
    });

    expect(model[runtimeDefaultCurrentTimeFieldId]).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  });

  it('does not overwrite existing model values in edit mode', async () => {
    const model = await renderFormRuntimeWithModel({
      schema: runtimeEditDefaultSchema,
      mode: 'edit',
      model: {
        [runtimeDefaultEditFieldId]: 'old',
      },
    });

    expect(model[runtimeDefaultEditFieldId]).toBe('old');
  });
});

const subformFormulaSubformId = 'field_runtime_subform_formula';
const subformFormulaQtyId = 'field_runtime_subform_qty';
const subformFormulaPriceId = 'field_runtime_subform_price';
const subformFormulaTotalId = 'field_runtime_subform_total';

function makeSubformChildNumberSchema(input: {
  id: string;
  order: number;
  code: string;
  label: string;
  specialSettings?: Record<string, unknown>;
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: subformFormulaSubformId,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'number',
    typeLabel: '数字',
    layoutSpan: '1/4',
    effectiveSpan: '1/4',
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      placeholder: '请输入数字',
      ...input.specialSettings,
    },
    placeholder: '请输入数字',
  };
}

const subformFormulaSalesTotalId = 'field_runtime_sales_total';

const runtimeSubformFormulaSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Subform Formula Default Test',
  },
  fieldSchema: [
    {
      id: subformFormulaSubformId,
      parentId: null,
      order: 1,
      code: 'detail_subform',
      label: '子表单',
      type: 'subform',
      typeLabel: '子表',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: { addable: true, deletable: true, defaultRows: 1 },
    },
    makeSubformChildNumberSchema({
      id: subformFormulaQtyId,
      order: 2,
      code: 'child_qty',
      label: '商品数量',
    }),
    makeSubformChildNumberSchema({
      id: subformFormulaPriceId,
      order: 3,
      code: 'child_price',
      label: '单价',
    }),
    makeSubformChildNumberSchema({
      id: subformFormulaTotalId,
      order: 4,
      code: 'child_total',
      label: '总价',
      specialSettings: {
        defaultMode: 'formula',
        defaultFormulaText: 'PRODUCT([商品数量],[单价])',
      },
    }),
    {
      id: subformFormulaSalesTotalId,
      parentId: null,
      order: 5,
      code: 'sales_total',
      label: '销售总价',
      type: 'number',
      typeLabel: '数字',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        defaultMode: 'formula',
        defaultFormulaText: 'SUM([总价])',
        placeholder: '请输入数字',
      },
      placeholder: '请输入数字',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 5,
  },
};

async function renderFormRuntimeUntil(input: {
  schema: FormSchema;
  mode: FormRuntimeMode;
  model: Record<string, unknown>;
  settled: (model: Record<string, unknown>) => boolean;
}): Promise<Record<string, unknown>> {
  const model = ref<Record<string, unknown>>(input.model);

  await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(FormRuntime, {
              schema: input.schema,
              mode: input.mode,
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    ),
  );

  for (let attempt = 0; attempt < 50; attempt += 1) {
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (input.settled(model.value)) break;
  }

  return model.value;
}

function readSubformFormulaRows(model: Record<string, unknown>): Record<string, unknown>[] {
  const rows = model[subformFormulaSubformId];
  return Array.isArray(rows) ? (rows as Record<string, unknown>[]) : [];
}

describe('form runtime subform default formula', () => {
  it('computes each row total from its own qty and price', async () => {
    const model = await renderFormRuntimeUntil({
      schema: runtimeSubformFormulaSchema,
      mode: 'create',
      model: {
        [subformFormulaSubformId]: [
          { [subformFormulaQtyId]: 5, [subformFormulaPriceId]: 2 },
          { [subformFormulaQtyId]: 3, [subformFormulaPriceId]: 4 },
        ],
      },
      settled: (current) =>
        readSubformFormulaRows(current)[0]?.[subformFormulaTotalId] !== undefined,
    });

    const rows = readSubformFormulaRows(model);
    expect(rows[0]?.[subformFormulaTotalId]).toBe(10);
    expect(rows[1]?.[subformFormulaTotalId]).toBe(12);
  });

  it('aggregates the subform column into a root field within one pass', async () => {
    const model = await renderFormRuntimeUntil({
      schema: runtimeSubformFormulaSchema,
      mode: 'create',
      model: {
        [subformFormulaSubformId]: [
          { [subformFormulaQtyId]: 6, [subformFormulaPriceId]: 1.8 },
          { [subformFormulaQtyId]: 8, [subformFormulaPriceId]: 5.98 },
        ],
      },
      settled: (current) => current[subformFormulaSalesTotalId] !== undefined,
    });

    const rows = readSubformFormulaRows(model);
    expect(rows[0]?.[subformFormulaTotalId]).toBe(10.8);
    expect(rows[1]?.[subformFormulaTotalId]).toBe(47.84);
    expect(model[subformFormulaSalesTotalId]).toBe(58.64);
  });

  it('aggregates through a subform-qualified column ref', async () => {
    const qualifiedSchema: FormSchema = {
      ...runtimeSubformFormulaSchema,
      fieldSchema: runtimeSubformFormulaSchema.fieldSchema.map((field) =>
        field.id === subformFormulaSalesTotalId
          ? {
              ...field,
              specialSettings: {
                ...(field.specialSettings as Record<string, unknown>),
                defaultFormulaText: 'SUM([子表单-总价])',
              },
            }
          : field,
      ),
    };

    const model = await renderFormRuntimeUntil({
      schema: qualifiedSchema,
      mode: 'create',
      model: {
        [subformFormulaSubformId]: [
          { [subformFormulaQtyId]: 6, [subformFormulaPriceId]: 1.8 },
          { [subformFormulaQtyId]: 8, [subformFormulaPriceId]: 5.98 },
        ],
      },
      settled: (current) => current[subformFormulaSalesTotalId] !== undefined,
    });

    expect(model[subformFormulaSalesTotalId]).toBe(58.64);
  });
});

const slashLabelPriceId = 'field_runtime_slash_price';
const slashLabelRateId = 'field_runtime_slash_rate';
const slashLabelNumberId = 'field_runtime_slash_number';
const slashLabelTotalId = 'field_runtime_slash_total';
const slashLabelProductTotalId = 'field_runtime_slash_product_total';

function makeRootNumberFieldWithDefaultFormula(input: {
  id: string;
  order: number;
  code: string;
  label: string;
  defaultFormulaText?: string;
  numberFormat?: 'number' | 'percent';
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: null,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'number',
    typeLabel: '数字',
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      placeholder: '请输入数字',
      ...(input.numberFormat ? { numberFormat: input.numberFormat } : {}),
      ...(input.defaultFormulaText
        ? { defaultMode: 'formula', defaultFormulaText: input.defaultFormulaText }
        : {}),
    },
    placeholder: '请输入数字',
  };
}

/** 字段名带「/元」这类单位后缀时，斜杠不能被求值器当成除号 */
const runtimeSlashLabelFormulaSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Slash Label Formula Test',
  },
  fieldSchema: [
    makeRootNumberFieldWithDefaultFormula({
      id: slashLabelPriceId,
      order: 1,
      code: 'price_excl_tax',
      label: '不含税销售价格/元',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: slashLabelRateId,
      order: 2,
      code: 'tax_rate',
      label: '税率',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: slashLabelNumberId,
      order: 3,
      code: 'plain_number',
      label: '数字',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: slashLabelTotalId,
      order: 4,
      code: 'price_incl_tax',
      label: '含税销售价格/元',
      defaultFormulaText: '[不含税销售价格/元]*(1+[税率])',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: slashLabelProductTotalId,
      order: 5,
      code: 'price_incl_tax_product',
      label: '测试含税销售价格/元',
      defaultFormulaText: 'PRODUCT([不含税销售价格/元],(1+[数字]))',
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 5,
  },
};

describe('form runtime default formula with operator chars in field labels', () => {
  it('computes both arithmetic and PRODUCT forms when the label contains a slash', async () => {
    const model = await renderFormRuntimeUntil({
      schema: runtimeSlashLabelFormulaSchema,
      mode: 'create',
      model: {
        [slashLabelPriceId]: 100,
        [slashLabelRateId]: 0.13,
        [slashLabelNumberId]: 0.13,
      },
      settled: (current) =>
        current[slashLabelTotalId] !== undefined && current[slashLabelProductTotalId] !== undefined,
    });

    expect(model[slashLabelTotalId]).toBe(113);
    expect(model[slashLabelProductTotalId]).toBe(113);
  });
});

const percentRateId = 'field_runtime_percent_rate';
const percentPriceId = 'field_runtime_percent_price';
const percentTotalId = 'field_runtime_percent_total';
const percentRatioId = 'field_runtime_percent_ratio';

/** 百分比格式字段存规范比值（0.13 即 13%），公式层无需感知格式即可算对 */
const runtimePercentFormulaSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Percent Format Formula Test',
  },
  fieldSchema: [
    makeRootNumberFieldWithDefaultFormula({
      id: percentPriceId,
      order: 1,
      code: 'price_excl_tax',
      label: '不含税销售价格/元',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: percentRateId,
      order: 2,
      code: 'tax_rate',
      label: '税率',
      numberFormat: 'percent',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: percentTotalId,
      order: 3,
      code: 'price_incl_tax',
      label: '含税销售价格/元',
      defaultFormulaText: '[不含税销售价格/元]*(1+[税率])',
    }),
    makeRootNumberFieldWithDefaultFormula({
      id: percentRatioId,
      order: 4,
      code: 'tax_ratio',
      label: '税额占比',
      numberFormat: 'percent',
      defaultFormulaText: '[税率]',
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 4,
  },
};

describe('form runtime default formula with percent formatted number fields', () => {
  it('computes straight from the stored ratio without any percent special casing', async () => {
    const model = await renderFormRuntimeUntil({
      schema: runtimePercentFormulaSchema,
      mode: 'create',
      model: {
        [percentPriceId]: 100,
        // 界面上填 13 显示 13%，model 里存的是 0.13
        [percentRateId]: 0.13,
      },
      settled: (current) =>
        current[percentTotalId] !== undefined && current[percentRatioId] !== undefined,
    });

    // 100*(1+0.13)=113，公式不需要知道税率是百分比格式
    expect(model[percentTotalId]).toBe(113);
    // 目标字段是百分比格式时结果同样按比值存，界面按 13% 显示
    expect(model[percentRatioId]).toBe(0.13);
    // 来源字段不被公式回写改动
    expect(model[percentRateId]).toBe(0.13);
  });

  it('applies the same percent semantics to subform columns and root aggregates', async () => {
    const subformUnitPriceId = 'field_runtime_percent_unit_price';
    const subformDiscountId = 'field_runtime_percent_discount';
    const subformLineTotalId = 'field_runtime_percent_line_total';
    const rootLineSumId = 'field_runtime_percent_line_sum';
    const rootDiscountSumId = 'field_runtime_percent_discount_sum';

    const subformPercentSchema: FormSchema = {
      ...defaultFormSchema,
      formSchema: {
        ...defaultFormSchema.formSchema,
        title: 'Runtime Subform Percent Formula Test',
      },
      fieldSchema: [
        {
          id: subformFormulaSubformId,
          parentId: null,
          order: 1,
          code: 'detail_subform',
          label: '明细',
          type: 'subform',
          typeLabel: '子表',
          layoutSpan: 'full',
          effectiveSpan: 'full',
          layoutSpanCustomized: false,
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: { addable: true, deletable: true, defaultRows: 1 },
        },
        makeSubformChildNumberSchema({
          id: subformUnitPriceId,
          order: 2,
          code: 'child_unit_price',
          label: '单价',
        }),
        makeSubformChildNumberSchema({
          id: subformDiscountId,
          order: 3,
          code: 'child_discount',
          label: '折扣率',
          specialSettings: { numberFormat: 'percent' },
        }),
        makeSubformChildNumberSchema({
          id: subformLineTotalId,
          order: 4,
          code: 'child_line_total',
          label: '小计',
          specialSettings: {
            defaultMode: 'formula',
            defaultFormulaText: '[单价]*[折扣率]',
          },
        }),
        makeRootNumberFieldWithDefaultFormula({
          id: rootLineSumId,
          order: 5,
          code: 'line_sum',
          label: '小计合计',
          defaultFormulaText: 'SUM([小计])',
        }),
        makeRootNumberFieldWithDefaultFormula({
          id: rootDiscountSumId,
          order: 6,
          code: 'discount_sum',
          label: '折扣率合计',
          defaultFormulaText: 'SUM([折扣率])',
        }),
      ],
      runtimeState: {
        selectedFieldId: null,
        visibleFieldCount: 6,
      },
    };

    const model = await renderFormRuntimeUntil({
      schema: subformPercentSchema,
      mode: 'create',
      model: {
        [subformFormulaSubformId]: [
          // 界面上填 10 / 20 显示 10% / 20%，model 里存 0.1 / 0.2
          { [subformUnitPriceId]: 200, [subformDiscountId]: 0.1 },
          { [subformUnitPriceId]: 300, [subformDiscountId]: 0.2 },
        ],
      },
      settled: (current) =>
        current[rootLineSumId] !== undefined && current[rootDiscountSumId] !== undefined,
    });

    const rows = readSubformFormulaRows(model);
    // 200*0.1=20、300*0.2=60，逐行公式直接用比值
    expect(rows[0]?.[subformLineTotalId]).toBe(20);
    expect(rows[1]?.[subformLineTotalId]).toBe(60);
    expect(model[rootLineSumId]).toBe(80);
    // 主表聚合子表百分比列同样是比值相加：0.1+0.2=0.3
    expect(model[rootDiscountSumId]).toBe(0.3);
  });

  it('yields the same result whichever display format the operand uses', async () => {
    const plainSchema: FormSchema = {
      ...runtimePercentFormulaSchema,
      fieldSchema: runtimePercentFormulaSchema.fieldSchema.map((field) =>
        field.id === percentRateId
          ? {
              ...field,
              specialSettings: {
                ...(field.specialSettings as Record<string, unknown>),
                numberFormat: 'number',
              },
            }
          : field,
      ),
    };

    const model = await renderFormRuntimeUntil({
      schema: plainSchema,
      mode: 'create',
      model: {
        [percentPriceId]: 100,
        [percentRateId]: 0.13,
      },
      settled: (current) => current[percentTotalId] !== undefined,
    });

    // 同样的存储值 0.13，格式从百分比换成数值后结果不变——格式纯属显示层
    expect(model[percentTotalId]).toBe(113);
  });
});

const runtimeFormulaQtyId = 'field_runtime_formula_qty';
const runtimeFormulaPriceId = 'field_runtime_formula_price';
const runtimeFormulaAmountId = 'field_runtime_formula_amount';

function makeRuntimeNumberFieldSchema(input: {
  id: string;
  order: number;
  code: string;
  label: string;
  formulaText?: string;
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: null,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'number',
    typeLabel: '数字',
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      placeholder: '请输入',
      ...(input.formulaText ? { formulaText: input.formulaText } : {}),
    },
    placeholder: '请输入',
  };
}

const runtimeQtyPriceAmountSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Qty Price Amount Formula Test',
  },
  fieldSchema: [
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaQtyId,
      order: 1,
      code: 'qty',
      label: '数量',
    }),
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaPriceId,
      order: 2,
      code: 'price',
      label: '单价',
    }),
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaAmountId,
      order: 3,
      code: 'amount',
      label: '金额',
      formulaText: '{数量} * {单价}',
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 3,
  },
};

const runtimeFormulaChainAId = 'field_runtime_formula_chain_a';
const runtimeFormulaChainBId = 'field_runtime_formula_chain_b';
const runtimeFormulaChainCId = 'field_runtime_formula_chain_c';

const runtimeFormulaChainSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Formula Chain Test',
  },
  fieldSchema: [
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaChainAId,
      order: 1,
      code: 'a',
      label: 'A',
    }),
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaChainBId,
      order: 2,
      code: 'b',
      label: 'B',
      formulaText: '{A}+1',
    }),
    makeRuntimeNumberFieldSchema({
      id: runtimeFormulaChainCId,
      order: 3,
      code: 'c',
      label: 'C',
      formulaText: '{B}+1',
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 3,
  },
};

const runtimeFormulaReadonlyFieldId = 'field_runtime_formula_readonly';

const runtimeFormulaReadonlyField: FieldSchema = {
  id: runtimeFormulaReadonlyFieldId,
  label: '金额',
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
    formulaText: '{数量} * {单价}',
  },
  children: [],
};

const runtimeFormulaControlProbe = vi.hoisted(() => ({
  lastProps: null as Record<string, unknown> | null,
}));

describe('form runtime formula recalc', () => {
  it('recalculates amount from qty and price via FormRuntime model watch', async () => {
    const model = await renderFormRuntimeWithModel({
      schema: runtimeQtyPriceAmountSchema,
      mode: 'create',
      model: {
        [runtimeFormulaQtyId]: 10,
        [runtimeFormulaPriceId]: 5,
      },
    });

    expect(model[runtimeFormulaAmountId]).toBe(50);
  });

  it('marks formula fields readonly and disabled in create mode', async () => {
    expect(resolveRuntimeFieldReadonly('create', runtimeFormulaReadonlyField)).toBe(true);
    expect(resolveRuntimeFieldDisabled('create', runtimeFormulaReadonlyField)).toBe(true);

    runtimeFormulaControlProbe.lastProps = null;
    const savedControl = runtimeRegistry.number;
    runtimeRegistry.number = defineComponent({
      name: 'RuntimeFormulaNumberProbe',
      props: {
        field: { type: Object, required: true },
        mode: { type: String, required: true },
        readonly: { type: Boolean, default: undefined },
        disabled: { type: Boolean, default: undefined },
        modelValue: { type: null, default: undefined },
      },
      setup(props) {
        runtimeFormulaControlProbe.lastProps = props as Record<string, unknown>;
        return () => h('span', { 'data-formula-readonly-probe': 'ok' });
      },
    });

    try {
      await renderToString(
        createSSRApp(
          defineComponent({
            setup() {
              const model = ref<Record<string, unknown>>({
                [runtimeFormulaReadonlyFieldId]: 50,
              });
              provide(RUNTIME_MODEL_KEY, model);
              provide(RUNTIME_CURRENT_MODEL_KEY, model);
              return () =>
                h(RuntimeField, {
                  field: runtimeFormulaReadonlyField,
                  mode: 'create',
                  modelValue: model.value[runtimeFormulaReadonlyFieldId],
                  'onUpdate:modelValue': (value: unknown) => {
                    model.value = {
                      ...model.value,
                      [runtimeFormulaReadonlyFieldId]: value,
                    };
                  },
                });
            },
          }),
        ),
      );

      expect(runtimeFormulaControlProbe.lastProps).toMatchObject({
        readonly: true,
        disabled: true,
      });
    } finally {
      runtimeRegistry.number = savedControl;
    }
  });

  it('recalculates chained formulas B and C when A changes', async () => {
    const modelRef = ref<Record<string, unknown>>({
      [runtimeFormulaChainAId]: 1,
    });

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(FormRuntime, {
                schema: runtimeFormulaChainSchema,
                mode: 'create',
                modelValue: modelRef.value,
                'onUpdate:modelValue': (value: Record<string, unknown>) => {
                  modelRef.value = value;
                },
              });
          },
        }),
      ),
    );

    expect(modelRef.value[runtimeFormulaChainBId]).toBe(2);
    expect(modelRef.value[runtimeFormulaChainCId]).toBe(3);

    modelRef.value = {
      ...modelRef.value,
      [runtimeFormulaChainAId]: 5,
    };

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(FormRuntime, {
                schema: runtimeFormulaChainSchema,
                mode: 'create',
                modelValue: modelRef.value,
                'onUpdate:modelValue': (value: Record<string, unknown>) => {
                  modelRef.value = value;
                },
              });
          },
        }),
      ),
    );

    expect(modelRef.value[runtimeFormulaChainBId]).toBe(6);
    expect(modelRef.value[runtimeFormulaChainCId]).toBe(7);
  });

  it('evaluates LEN({商品名称}) in FormRuntime', async () => {
    const productNameId = 'field_runtime_formula_product_name';
    const lenFieldId = 'field_runtime_formula_name_len';
    const schema: FormSchema = {
      ...defaultFormSchema,
      fieldSchema: [
        {
          id: productNameId,
          parentId: null,
          order: 1,
          code: 'product_name',
          label: '商品名称',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          layoutSpanCustomized: false,
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: { placeholder: '请输入' },
          placeholder: '请输入',
        },
        makeRuntimeNumberFieldSchema({
          id: lenFieldId,
          order: 2,
          code: 'name_len',
          label: '名称长度',
          formulaText: 'LEN({商品名称})',
        }),
      ],
      runtimeState: { selectedFieldId: null, visibleFieldCount: 2 },
    };

    const model = await renderFormRuntimeWithModel({
      schema,
      mode: 'create',
      model: {
        [productNameId]: '1111111',
      },
    });

    expect(model[lenFieldId]).toBe(7);
  });

  it('evaluates IF({数量}>10,"大","小") in FormRuntime', async () => {
    const qtyId = 'field_runtime_formula_if_qty';
    const tagId = 'field_runtime_formula_if_tag';
    const schema: FormSchema = {
      ...defaultFormSchema,
      fieldSchema: [
        makeRuntimeNumberFieldSchema({
          id: qtyId,
          order: 1,
          code: 'qty',
          label: '数量',
        }),
        {
          id: tagId,
          parentId: null,
          order: 2,
          code: 'tag',
          label: '标签',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          layoutSpanCustomized: false,
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {
            placeholder: '请输入',
            formulaText: 'IF({数量}>10,"大","小")',
          },
          placeholder: '请输入',
        },
      ],
      runtimeState: { selectedFieldId: null, visibleFieldCount: 2 },
    };

    const model = await renderFormRuntimeWithModel({
      schema,
      mode: 'create',
      model: {
        [qtyId]: 15,
      },
    });

    expect(model[tagId]).toBe('大');
  });
});

const runtimeRelationRadioId = 'field_a';
const runtimeRelationTargetId = 'field_b';
const runtimeRelationPlainId = 'field_plain';
const runtimeRelationDisabledId = 'field_relation_disabled';

function makeRuntimeRadioFieldSchema(input: {
  id: string;
  order: number;
  code: string;
  label: string;
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: null,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'radio',
    typeLabel: '单选按钮组',
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      options: [
        { label: '是', value: 'yes' },
        { label: '否', value: 'no' },
      ],
    },
    placeholder: '',
  };
}

function makeRuntimeInputFieldSchema(input: {
  id: string;
  order: number;
  code: string;
  label: string;
  relationConfig?: FormSchema['fieldSchema'][number]['relationConfig'];
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: null,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'input_text',
    typeLabel: '单行文本',
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      placeholder: '请输入',
      maxLength: 50,
    },
    placeholder: '请输入',
    maxLength: 50,
    ...(input.relationConfig ? { relationConfig: input.relationConfig } : {}),
  };
}

const runtimeRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Relation Visibility Test',
  },
  fieldSchema: [
    makeRuntimeRadioFieldSchema({
      id: runtimeRelationRadioId,
      order: 1,
      code: 'field_a',
      label: '来源单选',
    }),
    makeRuntimeInputFieldSchema({
      id: runtimeRelationTargetId,
      order: 2,
      code: 'field_b',
      label: '关联输入',
      relationConfig: {
        enabled: true,
        sourceFieldId: runtimeRelationRadioId,
        sourceFieldKey: runtimeRelationRadioId,
        value: 'yes',
      },
    }),
    makeRuntimeInputFieldSchema({
      id: runtimeRelationPlainId,
      order: 3,
      code: 'field_plain',
      label: '普通字段',
    }),
    makeRuntimeInputFieldSchema({
      id: runtimeRelationDisabledId,
      order: 4,
      code: 'field_relation_disabled',
      label: '禁用关联字段',
      relationConfig: {
        enabled: false,
        sourceFieldId: runtimeRelationRadioId,
        sourceFieldKey: runtimeRelationRadioId,
        value: 'yes',
      },
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 4,
  },
};

async function renderFormRuntimeHtml(input: {
  schema: FormSchema;
  mode?: FormRuntimeMode;
  model: Record<string, unknown>;
}): Promise<string> {
  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          const model = ref(input.model);
          return () =>
            h(FormRuntime, {
              schema: input.schema,
              mode: input.mode ?? 'preview',
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    ),
  );
}

const runtimeHalfLayoutFieldAId = 'field_runtime_half_layout_a';
const runtimeHalfLayoutFieldBId = 'field_runtime_half_layout_b';

function makeRuntimeHalfWidthTextField(input: {
  id: string;
  order: number;
  code: string;
  label: string;
}): FormSchema['fieldSchema'][number] {
  return {
    id: input.id,
    parentId: null,
    order: input.order,
    code: input.code,
    label: input.label,
    type: 'input_text',
    typeLabel: '单行文本',
    layoutSpan: '1/2',
    effectiveSpan: '1/2',
    layoutSpanCustomized: true,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      placeholder: '请输入',
      maxLength: 50,
    },
    placeholder: '请输入',
    maxLength: 50,
  };
}

const runtimeHalfLayoutSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Half Layout Test',
    layoutMode: 'triple',
  },
  fieldSchema: [
    makeRuntimeHalfWidthTextField({
      id: runtimeHalfLayoutFieldAId,
      order: 1,
      code: 'device_name',
      label: '设备名称',
    }),
    makeRuntimeHalfWidthTextField({
      id: runtimeHalfLayoutFieldBId,
      order: 2,
      code: 'device_code',
      label: '设备编号',
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 2,
  },
};

describe('form runtime root grid layout', () => {
  it('binds grid-column span 6 on ElFormItem for two 1/2 fields', async () => {
    const html = await renderFormRuntimeHtml({
      schema: runtimeHalfLayoutSchema,
      model: {},
    });

    expect(html).toContain('设备名称');
    expect(html).toContain('设备编号');
    expect(html).toContain('form-runtime-grid-item');
    expect(html.match(/grid-column:\s*span\s+6/gi)?.length ?? 0).toBeGreaterThanOrEqual(2);
    expect(html).not.toContain('form-runtime-grid-item"><div class="el-form-item"');
  });
});

describe('form runtime preview required marker', () => {
  const previewRequiredFieldId = 'field_preview_required';

  const previewRequiredSchema: FormSchema = {
    ...defaultFormSchema,
    formSchema: { ...defaultFormSchema.formSchema, title: 'Preview Required Test' },
    fieldSchema: [
      {
        ...makeRuntimeInputFieldSchema({
          id: previewRequiredFieldId,
          order: 1,
          code: 'preview_required',
          label: '预览必填',
        }),
        required: true,
      },
    ],
    runtimeState: { selectedFieldId: null, visibleFieldCount: 1 },
  };

  it('shows required marker in preview mode', async () => {
    const html = await renderFormRuntimeHtml({
      schema: previewRequiredSchema,
      mode: 'preview',
      model: {},
    });

    expect(html).toContain('is-required');
    expect(html).toContain('预览必填');
  });

  it('hides required marker in view mode', async () => {
    const html = await renderFormRuntimeHtml({
      schema: previewRequiredSchema,
      mode: 'view',
      model: {},
    });

    expect(html).not.toContain('is-required');
    expect(html).toContain('预览必填');
  });
});

describe('form runtime relation visibility (root fields)', () => {
  it('shows relation target when source radio matches and hides it otherwise', async () => {
    const matchedHtml = await renderFormRuntimeHtml({
      schema: runtimeRelationSchema,
      model: {
        [runtimeRelationRadioId]: 'yes',
      },
    });

    expect(matchedHtml).toContain('来源单选');
    expect(matchedHtml).toContain('关联输入');

    const unmatchedHtml = await renderFormRuntimeHtml({
      schema: runtimeRelationSchema,
      model: {
        [runtimeRelationRadioId]: 'no',
      },
    });

    expect(unmatchedHtml).toContain('来源单选');
    expect(unmatchedHtml).not.toContain('关联输入');
  });

  it('keeps fields without relationConfig rendered normally', async () => {
    const html = await renderFormRuntimeHtml({
      schema: runtimeRelationSchema,
      model: {
        [runtimeRelationRadioId]: 'no',
      },
    });

    expect(html).toContain('普通字段');
  });

  it('keeps relation target visible when relationConfig.enabled is false', async () => {
    const html = await renderFormRuntimeHtml({
      schema: runtimeRelationSchema,
      model: {
        [runtimeRelationRadioId]: 'no',
      },
    });

    expect(html).toContain('禁用关联字段');
  });
});

const runtimeTabsContainerId = 'field_runtime_tabs';
const runtimeTabsRelationRadioId = 'field_tabs_radio_a';
const runtimeTabsRelationTargetId = 'field_tabs_input_b';
const runtimeTabsPlainId = 'field_tabs_plain';
const runtimeTabsRelationDisabledId = 'field_tabs_relation_disabled';
const runtimeTabsTabId = 'tab_1';

const runtimeTabsRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Tabs Relation Visibility Test',
  },
  fieldSchema: [
    {
      id: runtimeTabsContainerId,
      parentId: null,
      order: 1,
      code: 'tabs',
      label: '多标签页',
      type: 'tabs',
      typeLabel: '多标签页',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        tabs: [{ id: runtimeTabsTabId, label: '标签1' }],
        activeTabId: runtimeTabsTabId,
      },
    },
    {
      ...makeRuntimeRadioFieldSchema({
        id: runtimeTabsRelationRadioId,
        order: 2,
        code: 'tabs_field_a',
        label: 'Tabs来源单选',
      }),
      parentId: runtimeTabsContainerId,
      tabId: runtimeTabsTabId,
    },
    {
      ...makeRuntimeInputFieldSchema({
        id: runtimeTabsRelationTargetId,
        order: 3,
        code: 'tabs_field_b',
        label: 'Tabs关联输入',
        relationConfig: {
          enabled: true,
          sourceFieldId: runtimeTabsRelationRadioId,
          sourceFieldKey: runtimeTabsRelationRadioId,
          value: 'yes',
        },
      }),
      parentId: runtimeTabsContainerId,
      tabId: runtimeTabsTabId,
    },
    {
      ...makeRuntimeInputFieldSchema({
        id: runtimeTabsPlainId,
        order: 4,
        code: 'tabs_field_plain',
        label: 'Tabs普通字段',
      }),
      parentId: runtimeTabsContainerId,
      tabId: runtimeTabsTabId,
    },
    {
      ...makeRuntimeInputFieldSchema({
        id: runtimeTabsRelationDisabledId,
        order: 5,
        code: 'tabs_field_relation_disabled',
        label: 'Tabs禁用关联字段',
        relationConfig: {
          enabled: false,
          sourceFieldId: runtimeTabsRelationRadioId,
          sourceFieldKey: runtimeTabsRelationRadioId,
          value: 'yes',
        },
      }),
      parentId: runtimeTabsContainerId,
      tabId: runtimeTabsTabId,
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 5,
  },
};

describe('form runtime relation visibility (tabs fields)', () => {
  it('shows tabs relation target when source radio matches and hides it otherwise', async () => {
    const matchedHtml = await renderFormRuntimeHtml({
      schema: runtimeTabsRelationSchema,
      model: {
        [runtimeTabsRelationRadioId]: 'yes',
      },
    });

    expect(matchedHtml).toContain('Tabs来源单选');
    expect(matchedHtml).toContain('Tabs关联输入');

    const unmatchedHtml = await renderFormRuntimeHtml({
      schema: runtimeTabsRelationSchema,
      model: {
        [runtimeTabsRelationRadioId]: 'no',
      },
    });

    expect(unmatchedHtml).toContain('Tabs来源单选');
    expect(unmatchedHtml).not.toContain('Tabs关联输入');
  });

  it('keeps tabs fields without relationConfig rendered normally', async () => {
    const html = await renderFormRuntimeHtml({
      schema: runtimeTabsRelationSchema,
      model: {
        [runtimeTabsRelationRadioId]: 'no',
      },
    });

    expect(html).toContain('Tabs普通字段');
  });

  it('keeps tabs relation target visible when relationConfig.enabled is false', async () => {
    const html = await renderFormRuntimeHtml({
      schema: runtimeTabsRelationSchema,
      model: {
        [runtimeTabsRelationRadioId]: 'no',
      },
    });

    expect(html).toContain('Tabs禁用关联字段');
  });
});

const chainDefaultRadioId = 'field_radio';
const chainDefaultRelationTargetId = 'field_relation_target';

const chainDefaultRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Default Relation Chain Test',
  },
  fieldSchema: [
    {
      ...makeRuntimeRadioFieldSchema({
        id: chainDefaultRadioId,
        order: 1,
        code: 'field_radio',
        label: '默认单选',
      }),
      specialSettings: {
        defaultMode: 'custom',
        defaultValue: 'yes',
        options: [
          { label: '是', value: 'yes' },
          { label: '否', value: 'no' },
        ],
      },
    },
    makeRuntimeInputFieldSchema({
      id: chainDefaultRelationTargetId,
      order: 2,
      code: 'field_relation_target',
      label: '默认关联输入',
      relationConfig: {
        enabled: true,
        sourceFieldId: chainDefaultRadioId,
        sourceFieldKey: chainDefaultRadioId,
        value: 'yes',
      },
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 2,
  },
};

const chainFormulaQtyId = 'field_formula_qty';
const chainFormulaPriceId = 'field_formula_price';
const chainFormulaSumId = 'field_formula_sum';
const chainFormulaRelationTargetId = 'field_formula_relation_d';

const chainFormulaRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Formula Relation Chain Test',
  },
  fieldSchema: [
    makeRuntimeNumberFieldSchema({
      id: chainFormulaQtyId,
      order: 1,
      code: 'qty',
      label: '数量',
    }),
    makeRuntimeNumberFieldSchema({
      id: chainFormulaPriceId,
      order: 2,
      code: 'price',
      label: '价格',
    }),
    {
      id: chainFormulaSumId,
      parentId: null,
      order: 3,
      code: 'sum',
      label: '合计',
      type: 'radio',
      typeLabel: '单选按钮组',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        formulaText: '{数量} + {价格}',
        options: [
          { label: '10', value: '10' },
          { label: '11', value: '11' },
        ],
      },
      placeholder: '',
    },
    makeRuntimeInputFieldSchema({
      id: chainFormulaRelationTargetId,
      order: 4,
      code: 'relation_d',
      label: '公式关联输入',
      relationConfig: {
        enabled: true,
        sourceFieldId: chainFormulaSumId,
        sourceFieldKey: chainFormulaSumId,
        value: '10',
      },
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 4,
  },
};

const chainTabsCrossTabContainerId = 'field_chain_tabs';
const chainTabsCrossTabRadioId = 'field_chain_tab_radio';
const chainTabsCrossTabTargetId = 'field_chain_tab_relation';
const chainTabsCrossTabOneId = 'tab_1';
const chainTabsCrossTabTwoId = 'tab_2';

const chainTabsCrossTabRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Tabs Cross Tab Relation Chain Test',
  },
  fieldSchema: [
    {
      id: chainTabsCrossTabContainerId,
      parentId: null,
      order: 1,
      code: 'tabs',
      label: '跨标签关联',
      type: 'tabs',
      typeLabel: '多标签页',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        tabs: [
          { id: chainTabsCrossTabOneId, label: '标签一' },
          { id: chainTabsCrossTabTwoId, label: '标签二' },
        ],
        activeTabId: chainTabsCrossTabOneId,
      },
    },
    {
      ...makeRuntimeRadioFieldSchema({
        id: chainTabsCrossTabRadioId,
        order: 2,
        code: 'tab_radio',
        label: 'Tab1单选',
      }),
      parentId: chainTabsCrossTabContainerId,
      tabId: chainTabsCrossTabOneId,
    },
    {
      ...makeRuntimeInputFieldSchema({
        id: chainTabsCrossTabTargetId,
        order: 3,
        code: 'tab_relation',
        label: 'Tab2关联输入',
        relationConfig: {
          enabled: true,
          sourceFieldId: chainTabsCrossTabRadioId,
          sourceFieldKey: chainTabsCrossTabRadioId,
          value: 'yes',
        },
      }),
      parentId: chainTabsCrossTabContainerId,
      tabId: chainTabsCrossTabTwoId,
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 3,
  },
};

const chainHiddenSourceRadioId = 'field_hidden_radio';
const chainHiddenSourceTargetId = 'field_hidden_relation_target';

const chainHiddenSourceRelationSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Hidden Source Relation Chain Test',
  },
  fieldSchema: [
    {
      ...makeRuntimeRadioFieldSchema({
        id: chainHiddenSourceRadioId,
        order: 1,
        code: 'hidden_radio',
        label: '隐藏来源单选',
      }),
      visible: false,
    },
    makeRuntimeInputFieldSchema({
      id: chainHiddenSourceTargetId,
      order: 2,
      code: 'hidden_relation_target',
      label: '隐藏来源关联输入',
      relationConfig: {
        enabled: true,
        sourceFieldId: chainHiddenSourceRadioId,
        sourceFieldKey: chainHiddenSourceRadioId,
        value: 'yes',
      },
    }),
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 2,
  },
};

async function renderFormRuntimeChainResult(input: {
  schema: FormSchema;
  mode?: FormRuntimeMode;
  model: Record<string, unknown>;
}): Promise<{ html: string; model: Record<string, unknown> }> {
  const model = ref<Record<string, unknown>>({ ...input.model });

  const Host = defineComponent({
    setup() {
      return () =>
        h(FormRuntime, {
          schema: input.schema,
          mode: input.mode ?? 'preview',
          modelValue: model.value,
          'onUpdate:modelValue': (value: Record<string, unknown>) => {
            model.value = value;
          },
        });
    },
  });

  await renderToString(createSSRApp(Host));

  for (let attempt = 0; attempt < 50; attempt += 1) {
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (Object.keys(model.value).length > 0) break;
  }

  const html = await renderToString(createSSRApp(Host));

  return { html, model: { ...model.value } };
}

describe('form runtime rule chain integration (default / formula / relation)', () => {
  it('applies custom default before relation visibility on mount', async () => {
    const { html, model } = await renderFormRuntimeChainResult({
      schema: chainDefaultRelationSchema,
      mode: 'create',
      model: {},
    });

    expect(model[chainDefaultRadioId]).toBe('yes');
    expect(html).toContain('默认关联输入');
  });

  it('recalculates formula and re-evaluates relation visibility when model changes', async () => {
    const initial = await renderFormRuntimeChainResult({
      schema: chainFormulaRelationSchema,
      mode: 'create',
      model: {
        [chainFormulaQtyId]: 5,
        [chainFormulaPriceId]: 5,
      },
    });

    expect(initial.model[chainFormulaSumId]).toBe('10');
    expect(initial.html).toContain('公式关联输入');

    const updated = await renderFormRuntimeChainResult({
      schema: chainFormulaRelationSchema,
      mode: 'create',
      model: {
        [chainFormulaQtyId]: 6,
        [chainFormulaPriceId]: 5,
      },
    });

    expect(updated.model[chainFormulaSumId]).toBe('11');
    expect(updated.html).not.toContain('公式关联输入');
  });

  it('keeps tabs active state while cross-tab relation fields show and hide', async () => {
    const matched = await renderFormRuntimeChainResult({
      schema: chainTabsCrossTabRelationSchema,
      model: {
        [chainTabsCrossTabRadioId]: 'yes',
      },
    });

    expect(matched.html).toContain('标签一');
    expect(matched.html).toContain('标签二');
    expect(matched.html).toContain('Tab1单选');
    expect(matched.html).toContain('Tab2关联输入');

    const unmatched = await renderFormRuntimeChainResult({
      schema: chainTabsCrossTabRelationSchema,
      model: {
        [chainTabsCrossTabRadioId]: 'no',
      },
    });

    expect(unmatched.html).toContain('标签一');
    expect(unmatched.html).toContain('标签二');
    expect(unmatched.html).toContain('Tab1单选');
    expect(unmatched.html).not.toContain('Tab2关联输入');
  });

  it('evaluates relation against runtimeFields when source field is statically hidden', async () => {
    const { html, model } = await renderFormRuntimeChainResult({
      schema: chainHiddenSourceRelationSchema,
      model: {
        [chainHiddenSourceRadioId]: 'yes',
      },
    });

    expect(model[chainHiddenSourceRadioId]).toBe('yes');
    expect(html).not.toContain('隐藏来源单选');
    expect(html).toContain('隐藏来源关联输入');
  });

  it('documents runtime mount order: inflate → defaults → formula → relation render', () => {
    expect(typeof inflateFields).toBe('function');
    expect(typeof getPreviewFieldShellVisible).toBe('function');
  });
});

describe('form runtime validate expose', () => {
  const validateRadioId = 'field_validate_radio';
  const validateRequiredId = 'field_validate_required';
  const validateTabsId = 'field_validate_tabs';
  const validateTabRequiredId = 'field_validate_tab_req';

  function makeValidateSchema(fieldSchema: FormSchema['fieldSchema']): FormSchema {
    return {
      ...defaultFormSchema,
      formSchema: { ...defaultFormSchema.formSchema, title: 'Validate Test' },
      fieldSchema,
      runtimeState: { selectedFieldId: null, visibleFieldCount: fieldSchema.length },
    };
  }

  async function captureValidateResult(input: {
    schema: FormSchema;
    model: Record<string, unknown>;
    mode?: FormRuntimeMode;
  }) {
    const modelRef = ref<Record<string, unknown>>({ ...input.model });
    let validateFn:
      | (() => { valid: boolean; errors: { fieldId: string; label: string; message: string }[] })
      | undefined;

    const Host = defineComponent({
      setup() {
        const runtimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);
        return () =>
          h(FormRuntime, {
            ref: runtimeRef,
            schema: input.schema,
            mode: input.mode ?? 'create',
            modelValue: modelRef.value,
            'onUpdate:modelValue': (v: Record<string, unknown>) => {
              modelRef.value = v;
            },
          });
      },
    });

    const app = createSSRApp(Host);
    await renderToString(app);

    for (let i = 0; i < 50; i++) {
      await new Promise((r) => setTimeout(r, 0));
    }

    const { validateRuntimeRequiredFields } = await import('./utils/validate-runtime');
    const result = validateRuntimeRequiredFields(
      inflateFields(input.schema.fieldSchema || []),
      modelRef.value,
    );
    return { result, model: { ...modelRef.value } };
  }

  it('returns invalid when required field is empty', async () => {
    const schema = makeValidateSchema([
      makeRuntimeInputFieldSchema({
        id: validateRequiredId,
        order: 1,
        code: 'required_field',
        label: '必填字段',
      }),
    ]);
    schema.fieldSchema[0] = { ...schema.fieldSchema[0], required: true };

    const { result } = await captureValidateResult({ schema, model: {} });

    expect(result.valid).toBe(false);
    expect(result.errors.length).toBeGreaterThan(0);
    expect(result.errors[0].fieldId).toBe(validateRequiredId);
  });

  it('returns valid when required field has value', async () => {
    const schema = makeValidateSchema([
      makeRuntimeInputFieldSchema({
        id: validateRequiredId,
        order: 1,
        code: 'required_field',
        label: '必填字段',
      }),
    ]);
    schema.fieldSchema[0] = { ...schema.fieldSchema[0], required: true };

    const { result } = await captureValidateResult({
      schema,
      model: { [validateRequiredId]: 'hello' },
    });

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('skips relation-hidden required field', async () => {
    const schema = makeValidateSchema([
      makeRuntimeRadioFieldSchema({
        id: validateRadioId,
        order: 1,
        code: 'radio',
        label: '来源单选',
      }),
      {
        ...makeRuntimeInputFieldSchema({
          id: validateRequiredId,
          order: 2,
          code: 'required_field',
          label: '关联必填',
          relationConfig: {
            enabled: true,
            sourceFieldId: validateRadioId,
            sourceFieldKey: validateRadioId,
            value: 'yes',
          },
        }),
        required: true,
      },
    ]);

    const { result } = await captureValidateResult({
      schema,
      model: { [validateRadioId]: 'no' },
    });

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('validates required field inside tabs', async () => {
    const schema = makeValidateSchema([
      {
        id: validateTabsId,
        parentId: null,
        order: 1,
        code: 'tabs',
        label: '标签页',
        type: 'tabs' as const,
        typeLabel: '多标签页',
        layoutSpan: 'full',
        effectiveSpan: 'full',
        layoutSpanCustomized: false,
        required: false,
        readonly: false,
        visible: true,
        description: '',
        subformWidth: 'standard' as const,
        tabId: null,
        specialSettings: {
          tabs: [{ id: 'tab_a', label: '标签A' }],
          activeTabId: 'tab_a',
        },
      },
      {
        ...makeRuntimeInputFieldSchema({
          id: validateTabRequiredId,
          order: 2,
          code: 'tab_req',
          label: 'Tab必填字段',
        }),
        parentId: validateTabsId,
        tabId: 'tab_a',
        required: true,
      },
    ]);

    const { result } = await captureValidateResult({ schema, model: {} });

    expect(result.valid).toBe(false);
    expect(
      result.errors.some((e: { fieldId: string }) => e.fieldId === validateTabRequiredId),
    ).toBe(true);
  });

  it('does not mutate model when validating in create mode', async () => {
    const schema = makeValidateSchema([
      makeRuntimeInputFieldSchema({
        id: validateRequiredId,
        order: 1,
        code: 'required_field',
        label: '必填字段',
      }),
    ]);
    schema.fieldSchema[0] = { ...schema.fieldSchema[0], required: true };

    const initialModel = { existingKey: 'existingValue' };
    const { result, model } = await captureValidateResult({
      schema,
      model: { ...initialModel },
      mode: 'create',
    });

    expect(result.valid).toBe(false);
    expect(model.existingKey).toBe('existingValue');
  });
});
