import { type Ref, createSSRApp, defineComponent, h, inject, ref } from 'vue';
import { afterEach, describe, expect, it } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FormSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_MODEL_KEY, RUNTIME_SCOPE_KEY } from './context';
import { demoFieldIds } from './dev-fixture';
import FormRuntime from './form-runtime.vue';
import { runtimeRegistry } from './runtime-registry';
import type { RuntimeFieldComponent } from './runtime-registry';

const scopeTestSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Runtime Scope Test',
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
  scope: unknown;
  modelRef: Ref<Record<string, unknown>> | null;
} = {
  scope: undefined,
  modelRef: null,
};

const ScopeProbeControl = defineComponent({
  name: 'RuntimeScopeProbeControl',
  setup() {
    probeState.scope = inject(RUNTIME_SCOPE_KEY, undefined);
    probeState.modelRef = inject(RUNTIME_MODEL_KEY, null);
    return () => h('span', { 'data-probe': 'runtime-scope' });
  },
});

let savedInputTextControl: RuntimeFieldComponent | undefined;

async function mountFormRuntime(
  model: Ref<Record<string, unknown>>,
  scope?: {
    systemId?: string;
    columnId?: string;
    formId?: string;
    instanceId?: string;
  },
): Promise<void> {
  const Host = defineComponent({
    setup() {
      return () =>
        h(FormRuntime, {
          schema: scopeTestSchema,
          mode: 'create',
          scope,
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

describe('form runtime scope', () => {
  afterEach(() => {
    if (savedInputTextControl !== undefined) {
      runtimeRegistry.input_text = savedInputTextControl;
    }
    probeState.scope = undefined;
    probeState.modelRef = null;
  });

  it('allows descendant controls to inject runtime scope', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ScopeProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '张三' });
    await mountFormRuntime(model);

    expect('scope' in probeState).toBe(true);
  });

  it('provides undefined scope by default', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ScopeProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '' });
    await mountFormRuntime(model);

    expect(probeState.scope).toBeUndefined();
  });

  it('provides scope when FormRuntime receives scope prop', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ScopeProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '' });
    const scope = {
      systemId: '100',
      columnId: '200',
      formId: 'form_1',
      instanceId: 'inst_1',
    };
    await mountFormRuntime(model, scope);

    expect(probeState.scope).toEqual(scope);
  });

  it('does not break existing runtime model injection', async () => {
    savedInputTextControl = runtimeRegistry.input_text;
    runtimeRegistry.input_text = ScopeProbeControl;

    const model = ref<Record<string, unknown>>({ [demoFieldIds.name]: '李四' });
    await mountFormRuntime(model);

    expect(probeState.modelRef).not.toBeNull();
    expect(probeState.modelRef?.value[demoFieldIds.name]).toBe('李四');
  });
});
