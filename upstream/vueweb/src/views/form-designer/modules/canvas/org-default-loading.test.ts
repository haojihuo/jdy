import { createRenderer, defineComponent, h, nextTick, ref, ssrContextKey } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { OrgMemberDto } from '@/service/api/org';
import { fetchDepartmentPickerData } from '@/features/department-picker';
import { fetchMemberPickerData } from '@/features/member-picker';
import {
  fetchCurrentOrgMember,
  resolveCurrentDepartmentRef,
} from '../../utils/department-field-utils';
import {
  ORG_DEFAULT_INITIALIZATION_KEY,
  createOrgDefaultInitialization,
} from '../../utils/org-default-initialization';
import DepartmentFieldView from './department-field-view.vue';
import MemberFieldView from './member-field-view.vue';

vi.mock('@/utils/storage', () => ({ localStg: { get: () => null } }));
vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({ userInfo: { userId: '1', mobile: '' } }),
}));
vi.mock('@/service/api/org', () => ({ fetchOrgDeptTree: vi.fn(), fetchOrgMembers: vi.fn() }));
vi.mock('@/features/department-picker', async (original) => ({
  ...(await original<typeof import('@/features/department-picker')>()),
  fetchDepartmentPickerData: vi.fn(),
}));
vi.mock('@/features/member-picker', async (original) => ({
  ...(await original<typeof import('@/features/member-picker')>()),
  fetchMemberPickerData: vi.fn(),
}));
vi.mock('../../utils/department-field-utils', async (original) => ({
  ...(await original<typeof import('../../utils/department-field-utils')>()),
  fetchCurrentOrgMember: vi.fn(),
  resolveCurrentDepartmentRef: vi.fn(),
}));

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return { promise, resolve, reject };
}

// 用 Vue 自定义渲染器执行真实挂载、watch 和 v-model，无需浏览器 DOM。
const renderer = createRenderer<Record<string, unknown>, Record<string, unknown>>({
  patchProp: () => {},
  insert: () => {},
  remove: () => {},
  createElement: () => ({}),
  createText: () => ({}),
  createComment: () => ({}),
  setText: () => {},
  setElementText: () => {},
  parentNode: () => null,
  nextSibling: () => null,
});

async function flush() {
  // flush 身份请求、Promise.all 以及 v-model 更新的连续微任务。
  // eslint-disable-next-line no-await-in-loop
  for (let index = 0; index < 8; index += 1) await Promise.resolve();
  await nextTick();
}

const currentMember = { id: 101, display_name: '当前成员' } as OrgMemberDto;
const currentDepartment = { id: '10', name: '当前部门' };
const memberData = {
  members: [
    {
      id: '101',
      name: '当前成员',
      orgId: '10',
      department: '当前部门',
      jobNo: '',
      permissionRole: 'employee' as const,
      status: 'normal' as const,
    },
  ],
  orgTree: [{ id: '10', name: '当前部门' }],
};
const departmentData = {
  tree: [{ ...currentDepartment, parentId: null }],
  flat: [currentDepartment],
};

function mountField(
  kind: 'member' | 'department',
  options: {
    initial?: unknown;
    enabled?: boolean;
    multiple?: boolean;
    readonly?: boolean;
    settings?: Record<string, unknown>;
  } = {},
) {
  const model = ref(options.initial ?? null);
  const defaults = createOrgDefaultInitialization();
  const component = {
    ...(kind === 'member' ? MemberFieldView : DepartmentFieldView),
    render: () => null,
  };
  const settings =
    kind === 'member'
      ? { defaultCurrentAccount: options.enabled !== false }
      : { defaultCurrentDepartment: options.enabled !== false };
  const specialSettings = { ...settings, ...options.settings };
  const app = renderer.createApp(
    defineComponent({
      setup: () => () =>
        h(component, {
          modelValue: model.value,
          'onUpdate:modelValue': (value: unknown) => {
            model.value = value;
          },
          specialSettings,
          multiple: options.multiple,
          readonly: options.readonly,
        }),
    }),
  );
  app.provide(ssrContextKey, {});
  app.provide(ORG_DEFAULT_INITIALIZATION_KEY, defaults.begin);
  app.component('ElPopover', defineComponent({ setup: () => () => null }));
  app.mount({});
  return { model, initializing: defaults.initializing, unmount: () => app.unmount() };
}

describe.each(['member', 'department'] as const)('%s default initialization', (kind) => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  function prepare() {
    const identity = deferred<any>();
    const candidates = deferred<any>();
    if (kind === 'member') {
      vi.mocked(fetchCurrentOrgMember).mockReturnValue(identity.promise);
      vi.mocked(fetchMemberPickerData).mockReturnValue(candidates.promise);
    } else {
      vi.mocked(resolveCurrentDepartmentRef).mockReturnValue(identity.promise);
      vi.mocked(fetchDepartmentPickerData).mockReturnValue(candidates.promise);
    }
    return {
      identity,
      candidates,
      current: kind === 'member' ? currentMember : currentDepartment,
      expected: kind === 'member' ? { id: '101', name: '当前成员' } : currentDepartment,
      data: kind === 'member' ? memberData : departmentData,
    };
  }

  it('fills the default before the candidate request finishes, including readonly fields', async () => {
    const pending = prepare();
    const field = mountField(kind, { readonly: true });
    expect(field.initializing.value).toBe(true);
    expect(
      kind === 'member' ? fetchMemberPickerData : fetchDepartmentPickerData,
    ).toHaveBeenCalledTimes(1);
    pending.identity.resolve(pending.current);
    await flush();
    expect(field.model.value).toEqual(pending.expected);
    expect(field.initializing.value).toBe(false);
    pending.candidates.resolve(pending.data);
    await flush();
    expect(field.model.value).toEqual(pending.expected);
    if (kind === 'member') expect(fetchCurrentOrgMember).toHaveBeenCalledTimes(1);
    field.unmount();
  });

  it.each([{ initial: { id: 'saved', name: '已保存' } }, { enabled: false }, { multiple: true }])(
    'preserves existing values and disabled/multiple default rules: %j',
    async (options) => {
      const pending = prepare();
      const field = mountField(kind, { ...options, readonly: true });
      expect(field.initializing.value).toBe(false);
      pending.identity.resolve(pending.current);
      pending.candidates.resolve(pending.data);
      await flush();
      expect(field.model.value).toEqual(options.initial ?? null);
      field.unmount();
    },
  );

  it('does not refill after a user selects and clears while identity is pending', async () => {
    const pending = prepare();
    const field = mountField(kind);
    field.model.value = { id: 'manual', name: '手选' };
    await nextTick();
    field.model.value = null;
    await nextTick();
    pending.identity.resolve(pending.current);
    pending.candidates.resolve(pending.data);
    await flush();
    expect(field.model.value).toBeNull();
    field.unmount();
  });

  it('does not emit after unmount', async () => {
    const pending = prepare();
    const field = mountField(kind);
    field.unmount();
    pending.identity.resolve(pending.current);
    pending.candidates.resolve(pending.data);
    await flush();
    expect(field.model.value).toBeNull();
    expect(field.initializing.value).toBe(false);
  });

  it('ends default loading when no current identity exists, without waiting for candidates', async () => {
    const pending = prepare();
    const field = mountField(kind);
    expect(field.initializing.value).toBe(true);
    pending.identity.resolve(null);
    await flush();
    expect(field.model.value).toBeNull();
    expect(field.initializing.value).toBe(false);
    pending.candidates.resolve(pending.data);
    await flush();
    field.unmount();
  });

  it('releases the mask on identity request failure', async () => {
    const pending = prepare();
    const field = mountField(kind);
    expect(field.initializing.value).toBe(true);
    pending.identity.reject(new Error('network'));
    await flush();
    expect(field.initializing.value).toBe(false);
    pending.candidates.resolve(pending.data);
    await flush();
    field.unmount();
  });

  if (kind === 'member') {
    it('fills a custom-scope default early only when that scope includes the current member', async () => {
      const pending = prepare();
      const field = mountField(kind, {
        settings: {
          scope: 'custom',
          customScopeMembers: [{ id: '101', name: '当前成员' }],
        },
      });
      pending.identity.resolve(pending.current);
      await flush();
      expect(field.model.value).toEqual(pending.expected);
      pending.candidates.resolve(pending.data);
      await flush();
      expect(field.model.value).toEqual(pending.expected);
      field.unmount();
    });

    it('keeps a current member outside a custom scope empty after loading', async () => {
      const pending = prepare();
      const field = mountField(kind, {
        settings: {
          scope: 'custom',
          customScopeMembers: [{ id: 'other', name: '其他成员' }],
        },
      });
      pending.identity.resolve(pending.current);
      await flush();
      expect(field.model.value).toBeNull();
      pending.candidates.resolve(pending.data);
      await flush();
      expect(field.model.value).toBeNull();
      field.unmount();
    });
  }

  it('still enforces the original selectable scope after loading', async () => {
    const pending = prepare();
    const field = mountField(kind, { settings: kind === 'member' ? { allowSelf: false } : {} });
    pending.identity.resolve(pending.current);
    await flush();
    expect(field.model.value).toEqual(kind === 'member' ? null : pending.expected);
    expect(field.initializing.value).toBe(kind === 'member');
    pending.candidates.resolve(kind === 'member' ? pending.data : { tree: [], flat: [] });
    await flush();
    expect(field.initializing.value).toBe(false);
    expect(field.model.value).toBeNull();
    field.unmount();
  });
});
