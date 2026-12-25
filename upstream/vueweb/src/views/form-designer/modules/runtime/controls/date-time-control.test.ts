/**
 * @vitest-environment happy-dom
 */
import { createApp, defineComponent, h, nextTick, provide, ref } from 'vue';
import ElementPlus, { ElMessage } from 'element-plus';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type {
  FieldSchema,
  FormSchema,
  PersistedFieldSchema,
} from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import FormRuntime from '../form-runtime.vue';
import {
  STRICT_DATE_INPUT_SCOPE_KEY,
  createStrictDateInputScope,
} from '../utils/strict-date-input-guard';
import DateRangeControl from './date-range-control.vue';
import DateTimeControl from './date-time-control.vue';

function dateField(format: string, id = 'field_date'): FieldSchema {
  return {
    id,
    label: '日期',
    type: 'date_time',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: { format, placeholder: id },
    children: [],
  };
}

function rangeField(format: string): FieldSchema {
  return {
    ...dateField(format, 'field_range'),
    label: '日期范围',
    type: 'date_range',
    specialSettings: {
      format,
      startPlaceholder: 'range-start',
      endPlaceholder: 'range-end',
    },
  };
}

const mounted: { app: ReturnType<typeof createApp> | null; host: HTMLElement | null } = {
  app: null,
  host: null,
};

beforeEach(() => {
  vi.spyOn(ElMessage, 'warning').mockImplementation(() => ({ close() {} }) as never);
});

const extraMounts: { app: ReturnType<typeof createApp>; host: HTMLElement }[] = [];

afterEach(() => {
  mounted.app?.unmount();
  mounted.host?.remove();
  mounted.app = null;
  mounted.host = null;
  extraMounts.forEach((item) => {
    item.app.unmount();
    item.host.remove();
  });
  extraMounts.length = 0;
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

function warningTexts(): string[] {
  return vi.mocked(ElMessage.warning).mock.calls.map((call) => {
    const arg = call[0];
    if (typeof arg === 'string') return arg;
    if (arg && typeof arg === 'object' && 'message' in arg) return String(arg.message);
    return '';
  });
}

function mountDate(format: string, initial: string | undefined, disabled = false) {
  const host = document.createElement('div');
  document.body.appendChild(host);
  const model = ref<string | undefined>(initial);
  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          h(DateTimeControl, {
            field: dateField(format),
            mode: 'create',
            disabled,
            modelValue: model.value,
            'onUpdate:modelValue': (value: string | undefined) => {
              model.value = value;
            },
          });
      },
    }),
  );
  app.use(ElementPlus);
  app.mount(host);
  mounted.app = app;
  mounted.host = host;
  const input = host.querySelector('input');
  if (!(input instanceof HTMLInputElement)) throw new Error('日期输入框未渲染');
  return { model, input, host };
}

function mountRange(initial: string[] | undefined) {
  const host = document.createElement('div');
  document.body.appendChild(host);
  const model = ref<string[] | undefined>(initial);
  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          h(DateRangeControl, {
            field: rangeField('YYYY-MM-DD'),
            mode: 'create',
            modelValue: model.value,
            'onUpdate:modelValue': (value: string[] | undefined) => {
              model.value = value;
            },
          });
      },
    }),
  );
  app.use(ElementPlus);
  app.mount(host);
  mounted.app = app;
  mounted.host = host;
  const inputs = [...host.querySelectorAll('input')];
  if (inputs.length < 2) throw new Error('日期范围输入框未渲染');
  return {
    model,
    start: inputs[0] as HTMLInputElement,
    end: inputs[1] as HTMLInputElement,
  };
}

async function typeText(input: HTMLInputElement, text: string) {
  input.focus();
  input.value = text;
  input.dispatchEvent(new InputEvent('input', { bubbles: true, data: text }));
  await nextTick();
}

async function typeCharacters(input: HTMLInputElement, text: string) {
  await typeText(input, '');
  for (let length = 1; length <= text.length; length += 1) {
    // 每个按键之间等待渲染，模拟真实连续输入。
    // eslint-disable-next-line no-await-in-loop
    await typeText(input, text.slice(0, length));
  }
}

async function leaveBy(input: HTMLInputElement, how: 'blur' | 'tab' | 'enter' | 'outside') {
  if (how === 'enter') {
    const event = new KeyboardEvent('keydown', {
      key: 'Enter',
      code: 'Enter',
      bubbles: true,
      cancelable: true,
    });
    input.dispatchEvent(event);
    await nextTick();
    return event;
  }
  if (how === 'tab') {
    const event = new KeyboardEvent('keydown', {
      key: 'Tab',
      code: 'Tab',
      bubbles: true,
      cancelable: true,
    });
    input.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(false);
  }
  if (how === 'outside') {
    document.body.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
  }
  input.dispatchEvent(new Event('change', { bubbles: true }));
  input.dispatchEvent(new FocusEvent('blur', { bubbles: false, relatedTarget: document.body }));
  await nextTick();
  return null;
}

describe('date time control strict typing', () => {
  it('accepts a leap day typed one character at a time', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '');
    await typeCharacters(input, '2028-02-29');
    await leaveBy(input, 'blur');
    expect(model.value).toBe('2028-02-29');
    expect(warningTexts()).toEqual([]);
  });

  it('accepts a correction to an invalid draft before blur', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '');
    await typeText(input, '2027-02-29');
    await typeText(input, '2028-02-29');
    await leaveBy(input, 'enter');
    expect(model.value).toBe('2028-02-29');
    expect(warningTexts()).toEqual([]);
  });

  it('still rejects an impossible date typed one character at a time', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '2028-02-29');
    await typeCharacters(input, '2027-02-29');
    await leaveBy(input, 'blur');
    expect(model.value).toBe('');
    expect(warningTexts().some((text) => text.includes('请输入有效日期'))).toBe(true);
  });
  it.each([['blur' as const], ['tab' as const], ['enter' as const], ['outside' as const]])(
    'rejects 2027-02-29 on %s and does not roll to March',
    async (how) => {
      const { model, input } = mountDate('YYYY-MM-DD', '2026-01-15');
      await nextTick();
      await typeText(input, '2027-02-29');
      await leaveBy(input, how);

      expect(model.value).not.toBe('2027-03-01');
      expect(model.value === '' || model.value === undefined).toBe(true);
      expect(warningTexts().some((text) => text.includes('请输入有效日期'))).toBe(true);
    },
  );

  it('rejects 2026-02-30 instead of rolling to March 2', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '');
    await typeText(input, '2026-02-30');
    await leaveBy(input, 'blur');
    expect(model.value).not.toBe('2026-03-02');
    expect(model.value === '' || model.value === undefined).toBe(true);
  });

  it('accepts a real leap day and an edited replacement', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '2026-01-15');
    await typeText(input, '2028-02-29');
    await leaveBy(input, 'blur');
    expect(model.value).toBe('2028-02-29');

    await typeText(input, '2000-02-29');
    await leaveBy(input, 'blur');
    expect(model.value).toBe('2000-02-29');
  });

  it.each(['1900-02-29', '2026-04-31', '2026-00-01', '2026-13-01', '2026-04-00'])(
    'rejects impossible date %s',
    async (text) => {
      const { model, input } = mountDate('YYYY-MM-DD', '2026-01-15');
      await typeText(input, text);
      await leaveBy(input, 'blur');
      expect(model.value).not.toBe('2027-03-01');
      expect(model.value).not.toBe('2026-05-01');
      expect(model.value).not.toBe('1900-03-01');
      expect(model.value === '' || model.value === undefined).toBe(true);
    },
  );

  it.each([
    ['YYYY-MM', '2026-00', '2026-01'],
    ['YYYY-MM', '2026-13', '2027-01'],
    ['YYYY-MM-DD HH:mm', '2028-02-29 24:00', '2028-03-01 00:00'],
    ['YYYY-MM-DD HH:mm', '2028-02-29 23:60', '2028-03-01 00:00'],
    ['YYYY-MM-DD HH:mm', '2028-02-29 12', '2028-02-29 12:00'],
    ['YYYY-MM-DD HH:mm:ss', '2028-02-29 23:59:60', '2028-03-01 00:00:00'],
    ['YYYY-MM-DD HH:mm:ss', '2028-02-29 23:59', '2028-02-29 23:59:00'],
    ['YYYY-MM-DD HH:mm:ss', '2027-02-29 10:00:00', '2027-03-01 10:00:00'],
  ])('rejects %s text %s instead of %s', async (format, text, rolled) => {
    const { model, input } = mountDate(format, '');
    await typeText(input, text);
    await leaveBy(input, 'blur');
    expect(model.value).not.toBe(rolled);
    expect(model.value === '' || model.value === undefined).toBe(true);
  });

  it.each([
    ['YYYY-MM', '2026-02'],
    ['YYYY-MM-DD HH:mm', '2028-02-29 23:59'],
    ['YYYY-MM-DD HH:mm:ss', '2028-02-29 23:59:59'],
  ])('accepts %s text %s', async (format, text) => {
    const { model, input } = mountDate(format, '');
    await typeText(input, text);
    await leaveBy(input, 'blur');
    expect(model.value).toBe(text);
  });

  it('blocks a focused illegal value inside its own scope, then accepts a later clear', async () => {
    const scope = createStrictDateInputScope();
    const otherScope = createStrictDateInputScope();
    const host = document.createElement('div');
    document.body.appendChild(host);
    const model = ref<string | undefined>('2026-01-15');
    const app = createApp(
      defineComponent({
        setup() {
          provide(STRICT_DATE_INPUT_SCOPE_KEY, scope);
          return () =>
            h(DateTimeControl, {
              field: dateField('YYYY-MM-DD'),
              mode: 'create',
              modelValue: model.value,
              'onUpdate:modelValue': (value: string | undefined) => {
                model.value = value;
              },
            });
        },
      }),
    );
    app.use(ElementPlus);
    app.mount(host);
    mounted.app = app;
    mounted.host = host;
    const input = host.querySelector('input');
    if (!(input instanceof HTMLInputElement)) throw new Error('日期输入框未渲染');

    await typeText(input, '2027-02-29');
    expect(otherScope.flush()).toEqual([]);
    expect(model.value).toBe('2026-01-15');
    const errors = scope.flush();
    expect(errors).toHaveLength(1);
    expect(errors[0]?.message).toContain('请输入有效日期');
    expect(model.value).not.toBe('2027-03-01');
    expect(model.value).not.toBe('2026-01-15');
    await nextTick();

    input.focus();
    input.value = '';
    input.dispatchEvent(new InputEvent('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    input.dispatchEvent(new FocusEvent('blur', { bubbles: false }));
    await nextTick();
    expect(scope.flush()).toEqual([]);
    expect(model.value === '' || model.value === undefined).toBe(true);
  });

  it('keeps a disabled field on its current value', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '2026-06-01', true);
    await nextTick();
    expect(input.disabled).toBe(true);
    input.value = '2027-02-29';
    input.dispatchEvent(new InputEvent('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    input.dispatchEvent(new FocusEvent('blur', { bubbles: false }));
    await nextTick();
    expect(model.value).toBe('2026-06-01');
  });

  it('selects a day from the calendar and can clear an existing value', async () => {
    const { model, input } = mountDate('YYYY-MM-DD', '2026-01-15');
    await nextTick();
    expect(input.value).toBe('2026-01-15');

    await typeText(input, '2027-02-29');
    input.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    await nextTick();
    const cell = document.querySelector('.el-date-table td.available .el-date-table-cell');
    expect(cell).toBeTruthy();
    cell?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    cell?.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
    cell?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await nextTick();
    expect(model.value).not.toBe('2027-03-01');
    expect(model.value).not.toBe('2026-01-15');
    expect(model.value).toMatch(/^\d{4}-\d{2}-\d{2}$/);

    input.value = '';
    input.dispatchEvent(new InputEvent('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    input.dispatchEvent(new FocusEvent('blur', { bubbles: false }));
    await nextTick();
    expect(model.value === '' || model.value === undefined).toBe(true);
  });
});

describe('date range control strict typing', () => {
  it('accepts a range side typed character by character', async () => {
    const { model, end } = mountRange(['2026-03-01', '2026-03-31']);
    await typeCharacters(end, '2028-02-29');
    await leaveBy(end, 'blur');
    expect(model.value).toEqual(['2026-03-01', '2028-02-29']);
    expect(warningTexts()).toEqual([]);
  });

  it('accepts a corrected invalid range draft', async () => {
    const { model, end } = mountRange(['2026-03-01', '2026-03-31']);
    await typeText(end, '2027-02-29');
    await typeText(end, '2028-02-29');
    await leaveBy(end, 'blur');
    expect(model.value).toEqual(['2026-03-01', '2028-02-29']);
  });

  it('clears only the illegal side and keeps the other committed day', async () => {
    const { model, start } = mountRange(['2026-03-01', '2026-03-31']);
    await nextTick();
    await typeText(start, '2026-02-30');
    await leaveBy(start, 'blur');
    expect(model.value?.[0]).not.toBe('2026-03-02');
    expect(model.value?.[1]).toBe('2026-03-31');
    expect(model.value?.[0] === '' || model.value?.[0] === undefined).toBe(true);
  });

  it('accepts a typed leap day on one side', async () => {
    const { model, end } = mountRange(['2026-03-01', '2026-03-31']);
    await typeText(end, '2028-02-29');
    await leaveBy(end, 'blur');
    expect(model.value).toEqual(['2026-03-01', '2028-02-29']);
  });

  it('enter on an illegal range side does not roll that side', async () => {
    const { model, start } = mountRange(['2026-03-01', '2026-03-31']);
    await typeText(start, '2027-02-29');
    const event = await leaveBy(start, 'enter');
    expect(event?.defaultPrevented).toBe(true);
    expect(model.value?.[0]).not.toBe('2027-03-01');
    expect(model.value?.[1]).toBe('2026-03-31');
    expect(model.value?.[0] === '' || model.value?.[0] === undefined).toBe(true);
  });
});

function persisted(
  partial: Pick<PersistedFieldSchema, 'id' | 'type' | 'label'> & Partial<PersistedFieldSchema>,
): PersistedFieldSchema {
  return {
    parentId: null,
    order: 1,
    code: partial.id,
    typeLabel: partial.label,
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    ...partial,
  };
}

const runtimeSchema: FormSchema = {
  ...defaultFormSchema,
  fieldSchema: [
    persisted({
      id: 'field_main',
      type: 'date_time',
      label: '主表日期',
      order: 1,
      specialSettings: { format: 'YYYY-MM-DD', placeholder: 'main-date' },
    }),
    persisted({
      id: 'field_default',
      type: 'date_time',
      label: '默认日期',
      order: 2,
      specialSettings: {
        format: 'YYYY-MM-DD',
        placeholder: 'default-date',
        defaultMode: 'custom',
        defaultValue: '2028-02-29',
      },
    }),
    persisted({
      id: 'field_readonly',
      type: 'date_time',
      label: '只读日期',
      order: 3,
      readonly: true,
      specialSettings: { format: 'YYYY-MM-DD', placeholder: 'readonly-date' },
    }),
    persisted({
      id: 'field_tabs',
      type: 'tabs',
      label: '多标签页',
      order: 4,
      layoutSpan: 'full',
      effectiveSpan: 'full',
      specialSettings: {
        tabs: [
          { id: 'tab_1', label: '页一' },
          { id: 'tab_2', label: '页二' },
        ],
      },
    }),
    persisted({
      id: 'field_tab_date',
      parentId: 'field_tabs',
      type: 'date_time',
      label: '标签日期',
      order: 5,
      tabId: 'tab_1',
      specialSettings: { format: 'YYYY-MM-DD', placeholder: 'tab-date' },
    }),
    persisted({
      id: 'field_tab_date_2',
      parentId: 'field_tabs',
      type: 'date_time',
      label: '第二页日期',
      order: 6,
      tabId: 'tab_2',
      specialSettings: { format: 'YYYY-MM-DD', placeholder: 'tab-date-2' },
    }),
    persisted({
      id: 'field_sub',
      type: 'subform',
      label: '子表',
      order: 7,
      layoutSpan: 'full',
      effectiveSpan: 'full',
      specialSettings: { defaultRows: 1, minRows: 1 },
    }),
    persisted({
      id: 'field_sub_date',
      parentId: 'field_sub',
      type: 'date_time',
      label: '子表日期',
      order: 8,
      specialSettings: { format: 'YYYY-MM-DD', placeholder: 'sub-date' },
    }),
    persisted({
      id: 'field_range',
      type: 'date_range',
      label: '范围',
      order: 9,
      specialSettings: {
        format: 'YYYY-MM-DD',
        startPlaceholder: 'runtime-range-start',
        endPlaceholder: 'runtime-range-end',
      },
    }),
  ],
};

async function waitForPlaceholder(placeholder: string, attempt = 0): Promise<HTMLInputElement> {
  const found = document.querySelector(`input[placeholder="${placeholder}"]`);
  if (found instanceof HTMLInputElement) return found;
  if (attempt >= 39) throw new Error(`未找到 ${placeholder}`);
  await new Promise((resolve) => {
    setTimeout(resolve, 25);
  });
  return waitForPlaceholder(placeholder, attempt + 1);
}

describe('form runtime date fields', () => {
  it('rejects illegal dates on the main form, tabs, and subform before submit', async () => {
    const host = document.createElement('div');
    document.body.appendChild(host);
    const model = ref<Record<string, unknown>>({
      field_main: '2026-01-15',
      field_readonly: '2026-06-01',
      field_tab_date: '2026-04-01',
      field_tab_date_2: '2026-08-08',
      field_sub: [{ field_sub_date: '2026-07-01' }],
      field_range: ['2026-03-01', '2026-03-31'],
    });
    const runtimeRef = ref<{
      validate: () => { valid: boolean; errors: { message: string }[] };
      validateUploads: () => { valid: boolean; errors: { message: string }[] };
    } | null>(null);
    const app = createApp(
      defineComponent({
        setup() {
          return () =>
            h(FormRuntime, {
              ref: runtimeRef,
              schema: runtimeSchema,
              mode: 'create',
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    );
    app.use(ElementPlus);
    app.mount(host);
    mounted.app = app;
    mounted.host = host;

    const main = await waitForPlaceholder('main-date');
    const tab = await waitForPlaceholder('tab-date');
    const sub = await waitForPlaceholder('sub-date');
    const rangeStart = await waitForPlaceholder('runtime-range-start');
    expect(await waitForPlaceholder('default-date')).toBeTruthy();
    expect((await waitForPlaceholder('readonly-date')).disabled).toBe(true);
    expect((await waitForPlaceholder('tab-date-2')).value).toBe('2026-08-08');

    await vi.waitFor(() => {
      expect(model.value.field_default).toBe('2028-02-29');
    });

    await typeText(main, '2027-02-29');
    const direct = runtimeRef.value?.validate();
    expect(direct?.valid).toBe(false);
    expect(direct?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(true);
    expect(model.value.field_main).not.toBe('2027-03-01');
    expect(model.value.field_main).not.toBe('2026-01-15');

    await typeText(tab, '2026-04-31');
    await leaveBy(tab, 'tab');
    expect(model.value.field_tab_date).not.toBe('2026-05-01');

    await typeText(sub, '2026-02-30');
    await leaveBy(sub, 'outside');
    expect((model.value.field_sub as { field_sub_date: string }[])[0]?.field_sub_date).not.toBe(
      '2026-03-02',
    );

    await typeText(rangeStart, '2027-02-29');
    const draft = runtimeRef.value?.validateUploads();
    expect(draft?.valid).toBe(false);
    expect(model.value.field_range).not.toEqual(['2027-03-01', '2026-03-31']);
    expect(model.value.field_readonly).toBe('2026-06-01');
    expect(model.value.field_default).toBe('2028-02-29');
  });
});

type RuntimeHandle = {
  validate: () => { valid: boolean; errors: { fieldId: string; message: string }[] };
  validateUploads: () => { valid: boolean; errors: { fieldId: string; message: string }[] };
};

function mountRuntime(schema: FormSchema, initial: Record<string, unknown>) {
  const host = document.createElement('div');
  document.body.appendChild(host);
  const model = ref<Record<string, unknown>>(initial);
  const runtimeRef = ref<RuntimeHandle | null>(null);
  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          h(FormRuntime, {
            ref: runtimeRef,
            schema,
            mode: 'create',
            modelValue: model.value,
            'onUpdate:modelValue': (value: Record<string, unknown>) => {
              model.value = value;
            },
          });
      },
    }),
  );
  app.use(ElementPlus);
  app.mount(host);
  extraMounts.push({ app, host });
  return { host, model, runtimeRef };
}

function singleDateSchema(placeholder: string, required = false): FormSchema {
  return {
    ...defaultFormSchema,
    fieldSchema: [
      persisted({
        id: 'field_date',
        type: 'date_time',
        label: '日期',
        required,
        order: 1,
        specialSettings: {
          format: 'YYYY-MM-DD',
          placeholder,
          defaultMode: 'none',
        },
      }),
    ],
  };
}

function sharedSurfaceSchema(prefix: string): FormSchema {
  return {
    ...defaultFormSchema,
    fieldSchema: [
      persisted({
        id: 'field_date',
        type: 'date_time',
        label: '日期',
        required: true,
        order: 1,
        specialSettings: {
          format: 'YYYY-MM-DD',
          placeholder: `${prefix}-date`,
          defaultMode: 'none',
        },
      }),
      persisted({
        id: 'field_tabs',
        type: 'tabs',
        label: '多标签页',
        order: 2,
        layoutSpan: 'full',
        effectiveSpan: 'full',
        specialSettings: { tabs: [{ id: 'tab_1', label: '页一' }] },
      }),
      persisted({
        id: 'field_tab_date',
        parentId: 'field_tabs',
        type: 'date_time',
        label: '标签日期',
        order: 3,
        tabId: 'tab_1',
        specialSettings: {
          format: 'YYYY-MM-DD',
          placeholder: `${prefix}-tab`,
          defaultMode: 'none',
        },
      }),
      persisted({
        id: 'field_sub',
        type: 'subform',
        label: '子表',
        order: 4,
        layoutSpan: 'full',
        effectiveSpan: 'full',
        specialSettings: { defaultRows: 1, minRows: 1 },
      }),
      persisted({
        id: 'field_sub_date',
        parentId: 'field_sub',
        type: 'date_time',
        label: '子表日期',
        order: 5,
        specialSettings: {
          format: 'YYYY-MM-DD',
          placeholder: `${prefix}-sub`,
          defaultMode: 'none',
        },
      }),
    ],
  };
}

function rangeSchema(format: string, prefix: string): FormSchema {
  return {
    ...defaultFormSchema,
    fieldSchema: [
      persisted({
        id: 'field_range',
        type: 'date_range',
        label: '范围',
        order: 1,
        specialSettings: {
          format,
          startPlaceholder: `${prefix}-start`,
          endPlaceholder: `${prefix}-end`,
        },
      }),
    ],
  };
}

async function waitIn(
  root: ParentNode,
  placeholder: string,
  attempt = 0,
): Promise<HTMLInputElement> {
  const found = root.querySelector(`input[placeholder="${placeholder}"]`);
  if (found instanceof HTMLInputElement) return found;
  if (attempt >= 39) throw new Error(`未找到 ${placeholder}`);
  await new Promise((resolve) => {
    setTimeout(resolve, 25);
  });
  return waitIn(root, placeholder, attempt + 1);
}

function surfaceModel(date = ''): Record<string, unknown> {
  return {
    field_date: date,
    field_tab_date: '2026-04-01',
    field_sub: [{ field_sub_date: '2026-07-01' }],
  };
}

describe('strict date scope and form validation', () => {
  it('drops the guard when the control unmounts and does not revive it', async () => {
    const scope = createStrictDateInputScope();
    const shown = ref(true);
    const host = document.createElement('div');
    document.body.appendChild(host);
    const model = ref<string | undefined>('2026-01-15');
    const app = createApp(
      defineComponent({
        setup() {
          provide(STRICT_DATE_INPUT_SCOPE_KEY, scope);
          return () =>
            shown.value
              ? h(DateTimeControl, {
                  field: dateField('YYYY-MM-DD', 'field_once'),
                  mode: 'create',
                  modelValue: model.value,
                  'onUpdate:modelValue': (value: string | undefined) => {
                    model.value = value;
                  },
                })
              : h('span');
        },
      }),
    );
    app.use(ElementPlus);
    app.mount(host);
    extraMounts.push({ app, host });
    const input = host.querySelector('input');
    if (!(input instanceof HTMLInputElement)) throw new Error('日期输入框未渲染');
    await typeText(input, '2027-02-29');
    expect(scope.size()).toBe(1);
    shown.value = false;
    await nextTick();
    expect(scope.size()).toBe(0);
    expect(scope.flush()).toEqual([]);
    expect(model.value).toBe('2026-01-15');
    shown.value = true;
    await nextTick();
    expect(scope.size()).toBe(1);
    expect(scope.flush()).toEqual([]);
    expect(model.value).toBe('2026-01-15');
  });

  it('keeps two forms with the same field id from changing each other', async () => {
    const formA = mountRuntime(sharedSurfaceSchema('form-a'), surfaceModel('2026-01-15'));
    const formB = mountRuntime(sharedSurfaceSchema('form-b'), surfaceModel(''));
    const inputA = await waitIn(formA.host, 'form-a-date');
    const tabA = await waitIn(formA.host, 'form-a-tab');
    const subA = await waitIn(formA.host, 'form-a-sub');
    const inputB = await waitIn(formB.host, 'form-b-date');
    const tabB = await waitIn(formB.host, 'form-b-tab');
    const subB = await waitIn(formB.host, 'form-b-sub');

    await typeText(inputA, '2027-02-29');
    expect(formA.model.value.field_date).toBe('2026-01-15');
    await typeText(tabA, '2026-04-31');
    await typeText(subA, '2026-02-30');
    await typeText(inputB, '2028-02-29');
    await typeText(tabB, '2000-02-29');
    await typeText(subB, '2028-02-29');

    const formABefore = JSON.parse(JSON.stringify(formA.model.value)) as Record<string, unknown>;
    expect(formABefore.field_date).not.toBe('2027-03-01');
    expect(formABefore.field_tab_date).not.toBe('2026-05-01');
    expect((formABefore.field_sub as { field_sub_date: string }[])[0]?.field_sub_date).not.toBe(
      '2026-03-02',
    );
    const resultB = formB.runtimeRef.value?.validate();
    expect(resultB?.valid).toBe(true);
    expect(resultB?.errors ?? []).toEqual([]);
    expect(formB.model.value.field_date).toBe('2028-02-29');
    expect(formB.model.value.field_tab_date).toBe('2000-02-29');
    expect((formB.model.value.field_sub as { field_sub_date: string }[])[0]?.field_sub_date).toBe(
      '2028-02-29',
    );
    expect(formA.model.value).toEqual(formABefore);

    const resultA = formA.runtimeRef.value?.validate();
    expect(resultA?.valid).toBe(false);
    expect(resultA?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(true);
    expect(formA.model.value.field_date).not.toBe('2027-03-01');
    expect(formA.model.value.field_tab_date).not.toBe('2026-05-01');
    expect(
      (formA.model.value.field_sub as { field_sub_date: string }[])[0]?.field_sub_date,
    ).not.toBe('2026-03-02');
    expect(formB.model.value.field_date).toBe('2028-02-29');
  });

  it('does not let an outer scope flush a nested form', async () => {
    const outer = createStrictDateInputScope();
    const host = document.createElement('div');
    document.body.appendChild(host);
    const model = ref<Record<string, unknown>>({ field_date: '2026-01-15' });
    const runtimeRef = ref<RuntimeHandle | null>(null);
    const app = createApp(
      defineComponent({
        setup() {
          provide(STRICT_DATE_INPUT_SCOPE_KEY, outer);
          return () =>
            h(FormRuntime, {
              ref: runtimeRef,
              schema: singleDateSchema('nested-date'),
              mode: 'create',
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    );
    app.use(ElementPlus);
    app.mount(host);
    extraMounts.push({ app, host });
    const input = await waitIn(host, 'nested-date');
    await typeText(input, '2027-02-29');
    expect(outer.size()).toBe(0);
    expect(outer.flush()).toEqual([]);
    expect(model.value.field_date).toBe('2026-01-15');
    const result = runtimeRef.value?.validate();
    expect(result?.valid).toBe(false);
    expect(model.value.field_date).not.toBe('2027-03-01');
    expect(model.value.field_date).not.toBe('2026-01-15');
  });

  it('remounts without a leftover guard from the previous form', async () => {
    const first = mountRuntime(singleDateSchema('gone-date'), { field_date: '2026-01-15' });
    const stale = await waitIn(first.host, 'gone-date');
    await typeText(stale, '2026-02-30');
    first.host.remove();
    extraMounts[extraMounts.length - 1]?.app.unmount();
    extraMounts.pop();

    const second = mountRuntime(singleDateSchema('back-date'), { field_date: '2026-06-06' });
    await waitIn(second.host, 'back-date');
    const result = second.runtimeRef.value?.validate();
    expect(result?.valid).toBe(true);
    expect(second.model.value.field_date).toBe('2026-06-06');
  });

  it('hides a date field without leaving its guard on the form', async () => {
    const visible = ref(true);
    const host = document.createElement('div');
    document.body.appendChild(host);
    const model = ref<Record<string, unknown>>({ field_date: '2026-01-15' });
    const runtimeRef = ref<RuntimeHandle | null>(null);
    const app = createApp(
      defineComponent({
        setup() {
          return () =>
            h(FormRuntime, {
              ref: runtimeRef,
              schema: {
                ...defaultFormSchema,
                fieldSchema: [
                  persisted({
                    id: 'field_date',
                    type: 'date_time',
                    label: '日期',
                    visible: visible.value,
                    order: 1,
                    specialSettings: {
                      format: 'YYYY-MM-DD',
                      placeholder: 'hide-date',
                      defaultMode: 'none',
                    },
                  }),
                ],
              },
              mode: 'create',
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    );
    app.use(ElementPlus);
    app.mount(host);
    extraMounts.push({ app, host });
    const input = await waitIn(host, 'hide-date');
    await typeText(input, '2027-02-29');
    visible.value = false;
    await nextTick();
    const result = runtimeRef.value?.validate();
    expect(result?.valid).toBe(true);
    expect(result?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(false);
    expect(model.value.field_date).not.toBe('2027-03-01');
    visible.value = true;
    await nextTick();
    await waitIn(host, 'hide-date');
    const again = runtimeRef.value?.validate();
    expect(again?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(false);
  });

  it('writes a focused legal date before required validation', async () => {
    const form = mountRuntime(singleDateSchema('required-date', true), { field_date: '' });
    const input = await waitIn(form.host, 'required-date');
    await typeText(input, '2028-02-29');
    const accepted = form.runtimeRef.value?.validate();
    expect(accepted?.valid).toBe(true);
    expect(form.model.value.field_date).toBe('2028-02-29');

    await typeText(input, '');
    const cleared = form.runtimeRef.value?.validate();
    expect(cleared?.valid).toBe(false);
    expect(cleared?.errors.some((error) => error.message.includes('必填'))).toBe(true);
    expect(form.model.value.field_date === '' || form.model.value.field_date === undefined).toBe(
      true,
    );
  });

  it('still rejects an illegal date on direct submit', async () => {
    const form = mountRuntime(singleDateSchema('bad-date', true), { field_date: '' });
    const input = await waitIn(form.host, 'bad-date');
    await typeText(input, '2026-02-30');
    const result = form.runtimeRef.value?.validate();
    expect(result?.valid).toBe(false);
    expect(result?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(true);
    expect(form.model.value.field_date).not.toBe('2026-03-02');
  });

  it('submits an ordered or equal range and rejects a reversed one', async () => {
    const ordered = mountRuntime(rangeSchema('YYYY-MM-DD', 'ordered'), { field_range: [] });
    await typeText(await waitIn(ordered.host, 'ordered-start'), '2028-03-01');
    await typeText(await waitIn(ordered.host, 'ordered-end'), '2028-03-10');
    const orderedResult = ordered.runtimeRef.value?.validate();
    expect(orderedResult?.valid).toBe(true);
    expect(ordered.model.value.field_range).toEqual(['2028-03-01', '2028-03-10']);

    const same = mountRuntime(rangeSchema('YYYY-MM-DD', 'same'), { field_range: [] });
    await typeText(await waitIn(same.host, 'same-start'), '2028-03-10');
    await typeText(await waitIn(same.host, 'same-end'), '2028-03-10');
    expect(same.runtimeRef.value?.validate()?.valid).toBe(true);
    expect(same.model.value.field_range).toEqual(['2028-03-10', '2028-03-10']);

    const reversed = mountRuntime(rangeSchema('YYYY-MM-DD', 'reversed'), {
      field_range: ['2026-03-01', '2026-03-31'],
    });
    await typeText(await waitIn(reversed.host, 'reversed-start'), '2028-03-10');
    await typeText(await waitIn(reversed.host, 'reversed-end'), '2028-03-01');
    const reversedResult = reversed.runtimeRef.value?.validate();
    expect(reversedResult?.valid).toBe(false);
    expect(reversedResult?.errors.some((error) => error.message.includes('不能早于'))).toBe(true);
    expect(reversed.model.value.field_range).not.toEqual(['2028-03-10', '2028-03-01']);
    expect(reversed.model.value.field_range).not.toEqual(['2028-03-01', '2028-03-10']);

    const draft = mountRuntime(rangeSchema('YYYY-MM-DD HH:mm', 'draft-time'), { field_range: [] });
    await typeText(await waitIn(draft.host, 'draft-time-start'), '2028-03-10 10:00');
    await typeText(await waitIn(draft.host, 'draft-time-end'), '2028-03-10 09:30');
    const draftResult = draft.runtimeRef.value?.validateUploads();
    expect(draftResult?.valid).toBe(false);
    expect(draft.model.value.field_range).not.toEqual(['2028-03-10 10:00', '2028-03-10 09:30']);
    expect(draft.model.value.field_range).not.toEqual(['2028-03-10 09:30', '2028-03-10 10:00']);
  });

  it('rejects an incomplete, cleared, or illegal range side without dropping the other valid day', async () => {
    const partial = mountRuntime(rangeSchema('YYYY-MM-DD', 'partial'), { field_range: [] });
    await typeText(await waitIn(partial.host, 'partial-start'), '2028-03-10');
    const partialResult = partial.runtimeRef.value?.validate();
    expect(partialResult?.valid).toBe(false);
    expect(partialResult?.errors.some((error) => error.message.includes('完整的日期范围'))).toBe(
      true,
    );
    expect(partial.model.value.field_range).toEqual(['2028-03-10', '']);

    const cleared = mountRuntime(rangeSchema('YYYY-MM', 'cleared'), {
      field_range: ['2026-03', '2026-05'],
    });
    await typeText(await waitIn(cleared.host, 'cleared-end'), '');
    const clearedResult = cleared.runtimeRef.value?.validate();
    expect(clearedResult?.valid).toBe(false);
    expect(cleared.model.value.field_range).toEqual(['2026-03', '']);

    const illegal = mountRuntime(rangeSchema('YYYY-MM-DD HH:mm:ss', 'illegal'), {
      field_range: ['2026-03-01 08:00:00', '2026-03-31 18:00:00'],
    });
    await typeText(await waitIn(illegal.host, 'illegal-start'), '2027-02-29 10:00:00');
    const illegalResult = illegal.runtimeRef.value?.validate();
    expect(illegalResult?.valid).toBe(false);
    expect(illegalResult?.errors.some((error) => error.message.includes('请输入有效日期'))).toBe(
      true,
    );
    expect(illegal.model.value.field_range).toEqual(['', '2026-03-31 18:00:00']);
  });

  it('accepts a later time and a later month without string ordering', async () => {
    const time = mountRuntime(rangeSchema('YYYY-MM-DD HH:mm', 'later-time'), { field_range: [] });
    await typeText(await waitIn(time.host, 'later-time-start'), '2028-03-10 09:00');
    await typeText(await waitIn(time.host, 'later-time-end'), '2028-03-10 10:00');
    expect(time.runtimeRef.value?.validate()?.valid).toBe(true);
    expect(time.model.value.field_range).toEqual(['2028-03-10 09:00', '2028-03-10 10:00']);

    const month = mountRuntime(rangeSchema('YYYY-MM', 'later-month'), { field_range: [] });
    await typeText(await waitIn(month.host, 'later-month-start'), '2026-03');
    await typeText(await waitIn(month.host, 'later-month-end'), '2026-05');
    expect(month.runtimeRef.value?.validate()?.valid).toBe(true);
    expect(month.model.value.field_range).toEqual(['2026-03', '2026-05']);

    const monthReversed = mountRuntime(rangeSchema('YYYY-MM', 'early-month'), { field_range: [] });
    await typeText(await waitIn(monthReversed.host, 'early-month-start'), '2026-05');
    await typeText(await waitIn(monthReversed.host, 'early-month-end'), '2026-03');
    const monthResult = monthReversed.runtimeRef.value?.validate();
    expect(monthResult?.valid).toBe(false);
    expect(monthReversed.model.value.field_range).not.toEqual(['2026-05', '2026-03']);
    expect(monthReversed.model.value.field_range).not.toEqual(['2026-03', '2026-05']);
  });
});
