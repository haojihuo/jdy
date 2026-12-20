import { createSSRApp, defineComponent, h, ref } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { systemManagePageKey } from '../../service/system-manage-page-key';
import RowDialog from './dialog.vue';

const probe = vi.hoisted(() => ({ models: [] as unknown[] }));
vi.mock('@/views/form-designer/modules/runtime/form-runtime.vue', async () => {
  const vue = await import('vue');
  return {
    default: vue.defineComponent({
      props: ['modelValue'],
      setup(props) {
        probe.models.push(props.modelValue);
        return () => vue.h('div', { class: 'runtime-probe' }, JSON.stringify(props.modelValue));
      },
    }),
  };
});
vi.mock('@/components/common/standard-dialog.vue', async () => {
  const vue = await import('vue');
  return {
    default: vue.defineComponent({
      setup:
        (_, { slots }) =>
        () =>
          vue.h('section', [slots.default?.(), slots.footer?.()]),
    }),
  };
});

async function renderDialog(options: {
  ready: boolean;
  mode?: 'create' | 'edit' | 'view';
  loading?: boolean;
  model?: Record<string, unknown>;
}) {
  const mode = options.mode ?? 'edit';
  const page = {
    rowDialogVisible: ref(true),
    rowDialogLoading: ref(options.loading ?? false),
    rowDialogTitle: ref('编辑'),
    rowDialogMode: ref(mode),
    rowDialogReadonly: ref(mode === 'view'),
    rowDialogIsDraft: ref(false),
    showSubmitButton: ref(true),
    showDraftButton: ref(true),
    rowDialogHasWritableField: ref(true),
    runtimeDialogModel: ref(options.model ?? {}),
    runtimeDialogModelReady: ref(options.ready),
    rowDialogRuntimeScope: ref({}),
    rowDialogUsesFormRuntime: ref(true),
    selectedFd: ref({ schema: { fieldSchema: [] } }),
    closeRowDialog: vi.fn(),
    setRowDialogValidate: vi.fn(),
    submitRowDialog: vi.fn(),
    submitDraftRowDialog: vi.fn(),
  };
  const app = createSSRApp(defineComponent({ setup: () => () => h(RowDialog) }));
  app.provide(systemManagePageKey, page as any);
  const passthrough = defineComponent({
    setup:
      (_, { slots }) =>
      () =>
        h('span', slots.default?.()),
  });
  app.component('ElIcon', passthrough);
  app.component('ElButton', passthrough);
  return renderToString(app);
}

describe('record dialog initialization', () => {
  beforeEach(() => {
    probe.models = [];
  });

  it('does not initialize an edit form with an empty model while record details are pending', async () => {
    const html = await renderDialog({ ready: false, loading: true });
    expect(probe.models).toHaveLength(0);
    expect(html).toContain('row-edit-dialog__loading-mask');
  });

  it('mounts with saved organization values and keeps the edit mask until controls are ready', async () => {
    const model = {
      member: { id: 'saved-user', name: '保存的人员' },
      department: { id: 'saved-dept', name: '保存的部门' },
    };
    const html = await renderDialog({ ready: true, model });
    expect(probe.models).toEqual([model]);
    expect(html).toContain('saved-user');
    expect(html).toContain('saved-dept');
    expect(html).toContain('row-edit-dialog__loading-mask');
    expect(html).not.toContain('row-edit-dialog__footer');
  });

  it('preserves view mode behavior after details are ready', async () => {
    const html = await renderDialog({ ready: true, mode: 'view' });
    expect(probe.models).toHaveLength(1);
    expect(html).not.toContain('row-edit-dialog__loading-mask');
    expect(html).not.toContain('row-edit-dialog__footer');
  });
});
