import { type ComputedRef, type Ref, createSSRApp, defineComponent, h, inject, ref } from 'vue';
import { afterEach, describe, expect, it } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FormSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_SCOPE_KEY,
} from './context';
import type { RuntimeModelContext, RuntimeScope } from './context';
import { demoFieldIds } from './dev-fixture';
import FormRuntime from './form-runtime.vue';
import { runtimeRegistry } from './runtime-registry';
import type { RuntimeFieldComponent } from './runtime-registry';

const contextTestSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Context Test',
  },
  fieldSchema: [
    {
      id: demoFieldIds.name,
      parentId: null,
      order: 1,
      code: 'name',
      label: '姓名',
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
      specialSettings: {},
      placeholder: '请输入姓名',
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 1,
  },
};

const probeState: {
  modelRef: Ref<Record<string, unknown>> | null;
  fieldsRef: ComputedRef<FieldSchema[]> | null;
} = {
  modelRef: null,
  fieldsRef: null,
};

const ProbeControl = defineComponent({
  name: 'RuntimeContextProbeControl',
  setup() {
    probeState.modelRef = inject(RUNTIME_MODEL_KEY, null);
    probeState.fieldsRef = inject(RUNTIME_FIELDS_KEY, null);
    return () => h('span', { 'data-probe': 'runtime-context' });
  },
});

let savedInputTextControl: RuntimeFieldComponent | undefined;

async function mountFormRuntime(model: Ref<Record<string, unknown>>): Promise<void> {
  const Host = defineComponent({
    setup() {
      return () =>
        h(FormRuntime, {
          schema: contextTestSchema,
          mode: 'create',
          modelValue: model.value,
          'onUpdate:modelValue': (value: Record<string, unknown>) => {
            model.value = value;
          },
        });
    },
  });

  const app = createSSRApp(Host);
  await renderToString(app);
}

describe('form runtime context', () => {
  it('exports all runtime injection keys from context.ts', () => {
    expect(RUNTIME_MODEL_KEY).toBeDefined();
    expect(RUNTIME_CURRENT_MODEL_KEY).toBeDefined();
    expect(RUNTIME_FIELDS_KEY).toBeDefined();
    expect(RUNTIME_SCOPE_KEY).toBeDefined();
  });

  it('exports runtime context types from context.ts', () => {
    const scope: RuntimeScope = { systemId: '1', columnId: '2' };
    const modelContext = null as RuntimeModelContext | null;
    expect(scope.systemId).toBe('1');
    expect(modelContext).toBeNull();
  });

  afterEach(() => {
    if (savedInputTextControl !== undefined) {
      runtimeRegistry.input_text = savedInputTextControl;
    }
    probeState.modelRef = null;
    probeState.fieldsRef = null;
  });

  it('provides runtime model to descendant controls', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '初始姓名' });
    await mountFormRuntime(model);

    expect(probeState.modelRef).not.toBeNull();
    expect(probeState.modelRef?.value[demoFieldIds.name]).toBe('初始姓名');
  });

  it('provides runtime fields to descendant controls', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '' });
    await mountFormRuntime(model);

    expect(probeState.fieldsRef).not.toBeNull();
    expect(probeState.fieldsRef?.value).toHaveLength(1);
    expect(probeState.fieldsRef?.value[0]?.id).toBe(demoFieldIds.name);
    expect(probeState.fieldsRef?.value[0]?.type).toBe('input_text');
  });

  it('reflects model updates through the provided ref', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '初始姓名' });
    await mountFormRuntime(model);

    expect(probeState.modelRef?.value[demoFieldIds.name]).toBe('初始姓名');

    probeState.modelRef!.value[demoFieldIds.name] = '更新姓名';

    expect(probeState.modelRef?.value[demoFieldIds.name]).toBe('更新姓名');
  });
});
