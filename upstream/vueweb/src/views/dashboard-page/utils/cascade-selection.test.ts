import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { DashboardWidget } from '../types/schema';
import {
  classifyParentRangeChange,
  commitDashboardFilterChange,
  confirmCascadeSelection,
  flushCascadeRecheck,
  membershipFromOptionPage,
  registerCascadeProbe,
  resetCascadeSelectionState,
  resolveValueMembership,
  retainCascadeValues,
  retireCascadeTask,
  scheduleCascadeRecheck,
  withCascadeWrite,
} from './cascade-selection';
import { type DashboardFilterState, isFilterActive, updateFilterRuntime } from './filter';

function filterWidget(id: string, parentId = ''): DashboardWidget {
  return {
    widgetId: id,
    widgetType: 'filter',
    rendererKey: 'filter',
    title: id,
    position: { x: 0, y: 0, w: 8, h: 3 },
    style: {
      filterKind: 'dropdown',
      filterLinkMode: parentId ? 'linked' : 'normal',
      linkedFilterWidgetId: parentId,
    },
  };
}

function select(input: {
  widgets: DashboardWidget[];
  state: DashboardFilterState;
  widgetId: string;
  values: string[];
}): void {
  updateFilterRuntime(input.widgets, input.state, {
    widgetId: input.widgetId,
    values: input.values,
    operator: 'in',
  });
}

/** 唐僧属于 3 班，孙悟空属于 1 班；上级清空表示不再限制。请求开始时记下当时的班级。 */
function nameOptionPage(classes: readonly string[], value: string) {
  const unrestricted = classes.length === 0;
  const allowed =
    (value === '唐僧' && (unrestricted || classes.includes('3班'))) ||
    (value === '孙悟空' && (unrestricted || classes.includes('1班')));
  return { values: allowed ? [value] : [], hasMore: false as const };
}

function applyCheckedName(input: {
  widgets: DashboardWidget[];
  state: DashboardFilterState;
  isCurrent: () => boolean;
}): Promise<void> {
  const classes = [...(input.state.class?.values ?? [])];
  return confirmCascadeSelection({
    readValues: () => input.state.name?.values ?? [],
    isCurrent: input.isCurrent,
    loadValuePage: async (value) => nameOptionPage(classes, value),
  }).then((next) => {
    if (!next || !input.isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(input.widgets, input.state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
}

test('上级扩大范围时保留仍然有效的下级选择', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let during: string[] = [];
  registerCascadeProbe('name', async ({ isCurrent }) => {
    during = [...(state.name?.values ?? [])];
    await applyCheckedName({ widgets, state, isCurrent });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['3班', '1班'],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.deepEqual(during, ['唐僧']);
  assert.deepEqual(state.class?.values, ['3班', '1班']);
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('上级缩小或切换范围时只移除真正越界的值', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['3班', '1班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧', '孙悟空'] });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    await applyCheckedName({ widgets, state, isCurrent });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  assert.deepEqual(state.name?.values, ['唐僧', '孙悟空']);
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班']);
  assert.deepEqual(state.name?.values, ['孙悟空']);
});

test('部分越界时保留仍在新范围内的已选值', () => {
  assert.deepEqual(
    retainCascadeValues({
      currentValues: ['唐僧', '孙悟空', '猪八戒'],
      requestedValues: ['唐僧', '孙悟空', '猪八戒'],
      membership: { 唐僧: 'present', 孙悟空: 'absent', 猪八戒: 'unknown' },
    }),
    ['唐僧', '猪八戒'],
  );
});

test('清空上级表示不限制时保留下级选择', async () => {
  resetCascadeSelectionState();
  const widgets = [
    filterWidget('class'),
    filterWidget('name', 'class'),
    filterWidget('subject', 'name'),
  ];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  select({ widgets, state, widgetId: 'subject', values: ['语文'] });
  const seen: string[] = [];
  registerCascadeProbe('name', async ({ isCurrent }) => {
    seen.push('name');
    assert.deepEqual(state.name?.values, ['唐僧']);
    await applyCheckedName({ widgets, state, isCurrent });
  });
  registerCascadeProbe('subject', async () => {
    seen.push('subject');
    assert.deepEqual(state.name?.values, ['唐僧']);
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: [],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.deepEqual(seen, ['name', 'subject']);
  assert.deepEqual(state.class?.values, []);
  assert.deepEqual(state.name?.values, ['唐僧']);
  assert.deepEqual(state.subject?.values, ['语文']);
});

test('为空切回未选值时解除旧条件，下级按不再限制复核', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  updateFilterRuntime(widgets, state, {
    widgetId: 'class',
    values: [],
    operator: 'is_empty',
  });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let checks = 0;
  registerCascadeProbe('name', async ({ isCurrent }) => {
    checks += 1;
    if (checks === 1) {
      assert.equal(
        isFilterActive({
          fieldId: 'class',
          operator: state.class?.operator ?? '',
          value: state.class?.values ?? [],
        }),
        false,
      );
    }
    await applyCheckedName({ widgets, state, isCurrent });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: [],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.equal(state.class?.operator, 'in');
  assert.deepEqual(state.class?.values, []);
  assert.equal(checks, 1);
  assert.deepEqual(state.name?.values, ['唐僧']);

  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班']);
  assert.deepEqual(state.name?.values, []);

  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: [],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.equal(
    isFilterActive({
      fieldId: 'class',
      operator: state.class?.operator ?? '',
      value: state.class?.values ?? [],
    }),
    false,
  );
  assert.deepEqual(state.name?.values, []);
});

test('多级级联按父子顺序复核，并让下级看到已剔除的越界值', async () => {
  resetCascadeSelectionState();
  const widgets = [
    filterWidget('class'),
    filterWidget('name', 'class'),
    filterWidget('subject', 'name'),
  ];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['3班', '1班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧', '孙悟空'] });
  select({ widgets, state, widgetId: 'subject', values: ['语文'] });
  const seen: string[] = [];
  registerCascadeProbe('name', async ({ isCurrent }) => {
    seen.push('name');
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => nameOptionPage([...(state.class?.values ?? [])], value),
    });
    if (!next) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  registerCascadeProbe('subject', async () => {
    seen.push('subject');
    assert.deepEqual(state.name?.values, ['唐僧']);
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['3班'],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.deepEqual(seen, ['name', 'subject']);
  assert.deepEqual(state.subject?.values, ['语文']);
});

test('加载中、请求失败或当前分页未包含已选值时不能判定失效', async () => {
  assert.equal(
    membershipFromOptionPage('唐僧', { values: ['孙悟空'], hasMore: true }, 'loading'),
    'unknown',
  );
  assert.equal(
    membershipFromOptionPage('唐僧', { values: [], hasMore: false }, 'error'),
    'unknown',
  );
  assert.equal(
    membershipFromOptionPage('唐僧', { values: ['孙悟空'], hasMore: true }, 'success'),
    'unknown',
  );
  assert.equal(
    await resolveValueMembership(
      '唐僧',
      async (page) =>
        page === 1 ? { values: ['孙悟空'], hasMore: true } : { values: ['唐僧'], hasMore: false },
      () => true,
    ),
    'present',
  );
  assert.equal(
    await resolveValueMembership(
      '唐僧',
      async () => Promise.reject(new Error('failed')),
      () => true,
    ),
    'unknown',
  );
  assert.deepEqual(
    retainCascadeValues({
      currentValues: ['唐僧'],
      requestedValues: ['唐僧'],
      membership: { 唐僧: 'unknown' },
    }),
    ['唐僧'],
  );
});

test('翻完整页后仍不存在的值才会被去掉', async () => {
  assert.equal(
    await resolveValueMembership(
      '孙悟空',
      async (page) =>
        page === 1 ? { values: ['唐僧'], hasMore: true } : { values: ['猪八戒'], hasMore: false },
      () => true,
    ),
    'absent',
  );
});

test('旧的级联校验不能覆盖新的选择', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  let releaseFirst: () => void = () => {};
  const firstGate = new Promise<void>((resolve) => {
    releaseFirst = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  let first = true;
  const applied: string[] = [];
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const waitingFirst = first;
    first = false;
    if (waitingFirst) {
      markEntered();
      await firstGate;
    }
    if (!isCurrent()) return;
    applied.push(waitingFirst ? 'old' : 'new');
  });
  const narrowed = {
    widgets,
    originId: 'class',
    previous: { operator: 'in', values: ['3班', '1班'] },
    next: { operator: 'in', values: ['1班'] },
  };
  scheduleCascadeRecheck(narrowed);
  await entered;
  scheduleCascadeRecheck({
    ...narrowed,
    next: { operator: 'in', values: ['2班'] },
  });
  releaseFirst();
  await flushCascadeRecheck();
  assert.deepEqual(applied, ['new']);
});

test('上级重新扩大后，尚未返回的旧校验不能删除重新有效的下级', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const classes = [...(state.class?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        markEntered();
        await gate;
        return nameOptionPage(classes, value);
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班', '3班'],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班', '3班']);
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('先收窄、校验未完成、再部分扩大时按当前范围重新校验', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '2班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  let checks = 0;
  registerCascadeProbe('name', async ({ isCurrent }) => {
    checks += 1;
    const check = checks;
    const classes = [...(state.class?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        if (check === 1) {
          markEntered();
          await gate;
        }
        return nameOptionPage(classes, value);
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班', '2班'],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班', '2班']);
  assert.equal(checks, 2);
  assert.deepEqual(state.name?.values, []);
});

test('上级清空后，尚未返回的旧校验不能删除下级选择', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const classes = [...(state.class?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        markEntered();
        await gate;
        return nameOptionPage(classes, value);
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: [],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, []);
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('切换运算符且值不变时仍要复核下级', async () => {
  assert.equal(
    classifyParentRangeChange({
      previousOperator: 'contains',
      nextOperator: 'not_contains',
      previousValues: ['北'],
      nextValues: ['北'],
    }),
    'narrowed',
  );
  assert.equal(
    classifyParentRangeChange({
      previousOperator: 'contains',
      nextOperator: 'contains',
      previousValues: ['北'],
      nextValues: ['北'],
    }),
    'unchanged',
  );
  resetCascadeSelectionState();
  const widgets = [filterWidget('region'), filterWidget('name', 'region')];
  const state: DashboardFilterState = {};
  updateFilterRuntime(widgets, state, {
    widgetId: 'region',
    values: ['北'],
    operator: 'contains',
  });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let checks = 0;
  registerCascadeProbe('name', async () => {
    checks += 1;
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'region',
    values: ['北'],
    operator: 'not_contains',
  });
  await flushCascadeRecheck();
  assert.equal(checks, 1);
  assert.equal(state.region?.operator, 'not_contains');
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('下级新增选择不会取消原有越界校验', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async () => {
        markEntered();
        await gate;
        return { values: [], hasMore: false };
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'name',
    values: ['唐僧', '孙悟空'],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班']);
  assert.deepEqual(state.name?.values, ['孙悟空']);
});

test('无关分支变化不会取消本分支的越界校验', async () => {
  resetCascadeSelectionState();
  const widgets = [
    filterWidget('class'),
    filterWidget('name', 'class'),
    filterWidget('region'),
    filterWidget('city', 'region'),
  ];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  select({ widgets, state, widgetId: 'region', values: ['南'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async () => {
        markEntered();
        await gate;
        return { values: [], hasMore: false };
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'region',
    values: ['北'],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.region?.values, ['北']);
  assert.deepEqual(state.name?.values, []);
});

test('扩大后新选的值，缩回原范围时会被移除', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班'] });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    await applyCheckedName({ widgets, state, isCurrent });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班', '3班'],
    operator: 'in',
  });
  await flushCascadeRecheck();
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'name',
    values: ['唐僧'],
    operator: 'in',
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班']);
  assert.deepEqual(state.name?.values, []);
});

test('组件卸载后，旧的越界结果不能再写回', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  const unregister = registerCascadeProbe('name', async ({ isCurrent }) => {
    const classes = [...(state.class?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        markEntered();
        await gate;
        return nameOptionPage(classes, value);
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  unregister();
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.class?.values, ['1班']);
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('下级配置变化后，旧的越界结果不能再写回', async () => {
  resetCascadeSelectionState();
  const widgets = [filterWidget('class'), filterWidget('name', 'class')];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'class', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'name', values: ['唐僧'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  registerCascadeProbe('name', async ({ isCurrent }) => {
    const classes = [...(state.class?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.name?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        markEntered();
        await gate;
        return nameOptionPage(classes, value);
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'name',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  retireCascadeTask('name');
  release();
  await flushCascadeRecheck();
  assert.deepEqual(state.name?.values, ['唐僧']);
});

test('A分支任务被替换时，同级B分支仍完成校验', async () => {
  resetCascadeSelectionState();
  const widgets = [
    filterWidget('parent'),
    filterWidget('A', 'parent'),
    filterWidget('child', 'A'),
    filterWidget('B', 'parent'),
  ];
  const state: DashboardFilterState = {};
  select({ widgets, state, widgetId: 'parent', values: ['1班', '3班'] });
  select({ widgets, state, widgetId: 'A', values: ['孙悟空'] });
  select({ widgets, state, widgetId: 'child', values: ['语文', '数学'] });
  select({ widgets, state, widgetId: 'B', values: ['唐僧', '孙悟空'] });
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  let markEntered: () => void = () => {};
  const entered = new Promise<void>((resolve) => {
    markEntered = resolve;
  });
  const seen: string[] = [];
  let childRuns = 0;
  registerCascadeProbe('A', async () => {
    seen.push('A');
  });
  registerCascadeProbe('child', async ({ isCurrent }) => {
    childRuns += 1;
    const run = childRuns;
    const branchA = [...(state.A?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.child?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => {
        if (run === 1) {
          markEntered();
          await gate;
        }
        const keep = branchA.includes('孙悟空') ? value === '语文' : value === '数学';
        return { values: keep ? [value] : [], hasMore: false };
      },
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'child',
        values: next,
        operator: 'in',
      });
    });
  });
  registerCascadeProbe('B', async ({ isCurrent }) => {
    seen.push('B');
    const classes = [...(state.parent?.values ?? [])];
    const next = await confirmCascadeSelection({
      readValues: () => state.B?.values ?? [],
      isCurrent,
      loadValuePage: async (value) => nameOptionPage(classes, value),
    });
    if (!next || !isCurrent()) return;
    withCascadeWrite(() => {
      commitDashboardFilterChange(widgets, state, {
        widgetId: 'B',
        values: next,
        operator: 'in',
      });
    });
  });
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'parent',
    values: ['1班'],
    operator: 'in',
  });
  await entered;
  commitDashboardFilterChange(widgets, state, {
    widgetId: 'A',
    values: ['唐僧'],
    operator: 'in',
  });
  release();
  await flushCascadeRecheck();
  assert.deepEqual(seen, ['A', 'B']);
  assert.equal(childRuns, 2);
  assert.deepEqual(state.A?.values, ['唐僧']);
  assert.deepEqual(state.child?.values, ['数学']);
  assert.deepEqual(state.B?.values, ['孙悟空']);
});

test('校验期间新增的下级选择不会被旧结果删掉', async () => {
  let values = ['唐僧'];
  const next = await confirmCascadeSelection({
    readValues: () => values,
    isCurrent: () => true,
    loadValuePage: async () => {
      values = ['唐僧', '猪八戒'];
      return { values: [], hasMore: false };
    },
  });
  assert.deepEqual(next, ['猪八戒']);
});
