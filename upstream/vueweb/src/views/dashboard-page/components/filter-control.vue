<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElCheckbox, ElIcon, ElInput, ElOption, ElPopover, ElSelect } from 'element-plus';
import type { PopoverInstance } from 'element-plus';
import { ArrowDown } from '@element-plus/icons-vue';
import type { DashboardWidget } from '../types/schema';
import { loadDashboardFilterOptionPage } from '../services/dashboard-filter-query';
import {
  confirmCascadeSelection,
  registerCascadeProbe,
  retainCascadeValues,
  retireCascadeTask,
  withCascadeWrite,
} from '../utils/cascade-selection';
import {
  type DashboardFilterChange,
  type DashboardFilterState,
  filterConfigurationKey,
  filterKind,
  filterNeedsValue,
  filterOperatorOptions,
  readFilterRuntime,
  resolveFilterSubmit,
} from '../utils/filter';

const props = withDefaults(
  defineProps<{
    widget: DashboardWidget;
    widgets: DashboardWidget[];
    runtime: DashboardFilterState;
    resolveDatasetId: (sourceId: string) => string;
    systemAppId?: number;
    dashboardColumnId?: number;
    dataQueryMode?: 'design' | 'published';
    queryRefreshSec?: number;
  }>(),
  {
    systemAppId: 0,
    dashboardColumnId: 0,
    dataQueryMode: 'design',
    queryRefreshSec: 0,
  },
);
const emit = defineEmits<{ change: [payload: DashboardFilterChange] }>();
/** 普通筛选按条件切换值控件：单选、多选、关键词。 */
const DROPDOWN_VALUE_MODES: Record<string, 'single' | 'multi' | 'keyword'> = {
  eq: 'single',
  neq: 'single',
  in: 'multi',
  not_in: 'multi',
  contains: 'keyword',
  not_contains: 'keyword',
};
const current = computed(() => readFilterRuntime(props.widget, props.runtime));
const kind = computed(() => filterKind(props.widget));
/** 切换到需要值的条件后，值未就绪前只在本地暂存，不提交。 */
const draftOperator = ref('');
const operator = computed(() => draftOperator.value || current.value.operator);
const valueMode = computed(() =>
  kind.value === 'dropdown' ? (DROPDOWN_VALUE_MODES[operator.value] ?? '') : '',
);
const usesOptions = computed(() => valueMode.value === 'single' || valueMode.value === 'multi');
const operators = computed(() => filterOperatorOptions(kind.value));
const fieldId = computed(() => props.widget.dataBinding?.filters?.[0]?.fieldId || '');
const label = computed(() => props.widget.dataBinding?.dimensions[0]?.fieldName || '筛选字段');
const options = ref<string[]>([]);
const optionsLoading = ref(false);
const optionsLoadError = ref('');
const optionHasMore = ref(false);
const optionPage = ref(0);
const optionSeq = ref(0);
let failedOptionLoad: { page: number; append: boolean } | null = null;
const pending = ref<string[]>([]);
const keywordText = ref('');
const keyword = ref('');
const appliedKeyword = ref('');
const open = ref(false);
const selectRef = ref<HTMLButtonElement | null>(null);
const popoverRef = ref<PopoverInstance | null>(null);
const optionPanelWidth = ref(0);

function syncOptionPanelLayout(): void {
  const width = selectRef.value?.getBoundingClientRect().width ?? 0;
  if (!Number.isFinite(width) || width <= 0) return;
  optionPanelWidth.value = width;
  if (open.value) {
    nextTick(() => {
      popoverRef.value?.popperRef?.popperInstanceRef?.update();
    });
  }
}

// 监听选择框外宽；弹层打开后，拖拽调整尺寸也同步宽度和定位，卸载时自动停止监听。
useResizeObserver(selectRef, syncOptionPanelLayout, { box: 'border-box' });

let keywordTimer: ReturnType<typeof setTimeout> | null = null;
const optionSignature = computed(() =>
  JSON.stringify({
    widgetId: props.widget.widgetId,
    fieldId: fieldId.value,
    targets: props.widget.style?.targetWidgetIds ?? [],
    linkMode: props.widget.style?.filterLinkMode ?? '',
    parentId: props.widget.style?.linkedFilterWidgetId ?? '',
    runtime: Object.fromEntries(
      Object.entries(props.runtime).filter(([widgetId]) => widgetId !== props.widget.widgetId),
    ),
    systemAppId: props.systemAppId,
    dashboardColumnId: props.dashboardColumnId,
    mode: props.dataQueryMode,
  }),
);

async function loadOptionPage(page: number, append: boolean, retry = false): Promise<void> {
  if (!retry && append && (optionsLoading.value || !optionHasMore.value)) return;
  const seq = append ? optionSeq.value : optionSeq.value + 1;
  if (!append) optionSeq.value = seq;
  optionsLoading.value = true;
  try {
    const result = await loadDashboardFilterOptionPage({
      widget: props.widget,
      widgets: props.widgets,
      runtime: props.runtime,
      resolveDatasetId: props.resolveDatasetId,
      systemAppId: Math.trunc(props.systemAppId ?? 0),
      dashboardColumnId: Math.trunc(props.dashboardColumnId ?? 0),
      mode: props.dataQueryMode === 'published' ? 'published' : 'design',
      page,
      keyword: appliedKeyword.value,
    });
    if (seq !== optionSeq.value) return;
    const merged = append ? [...options.value] : [];
    const seen = new Set(merged);
    for (const value of result.values) {
      if (!seen.has(value)) {
        seen.add(value);
        merged.push(value);
      }
    }
    if (JSON.stringify(options.value) !== JSON.stringify(merged)) options.value = merged;
    optionPage.value = page;
    optionHasMore.value = result.hasMore;
    optionsLoadError.value = '';
    failedOptionLoad = null;
  } catch {
    if (seq !== optionSeq.value) return;
    failedOptionLoad = { page, append };
    optionsLoadError.value = '选项加载失败';
  } finally {
    if (seq === optionSeq.value) optionsLoading.value = false;
  }
}

function reloadOptions(silent = false): void {
  if (!silent) {
    optionPage.value = 0;
    optionHasMore.value = false;
    options.value = [];
  }
  loadOptionPage(1, false).catch(() => {});
}

function loadMoreOptions(): void {
  if (optionsLoading.value || !optionHasMore.value) return;
  loadOptionPage(optionPage.value + 1, true).catch(() => {});
}

function retryOptions(): void {
  const failed = failedOptionLoad;
  if (!failed || optionsLoading.value) return;
  loadOptionPage(failed.page, failed.append, true).catch(() => {});
}

watch(keyword, (value) => {
  if (keywordTimer) clearTimeout(keywordTimer);
  keywordTimer = setTimeout(() => {
    keywordTimer = null;
    appliedKeyword.value = value.trim();
  }, 300);
});

watch(
  [optionSignature, appliedKeyword, usesOptions],
  () => {
    if (usesOptions.value) reloadOptions();
  },
  { immediate: true },
);

const optionPollMs = computed(() => {
  const sec = Number(props.queryRefreshSec);
  if (!Number.isFinite(sec) || sec <= 0) return 0;
  return Math.max(5, Math.trunc(sec)) * 1000;
});

let optionTimer: ReturnType<typeof setInterval> | null = null;

watch(
  optionPollMs,
  (ms) => {
    if (optionTimer) {
      clearInterval(optionTimer);
      optionTimer = null;
    }
    if (ms <= 0) return;
    optionTimer = setInterval(() => {
      if (!usesOptions.value || open.value || optionsLoading.value) return;
      reloadOptions(true);
    }, ms);
  },
  { immediate: true },
);

onUnmounted(() => {
  if (optionTimer) clearInterval(optionTimer);
  if (keywordTimer) clearTimeout(keywordTimer);
  optionSeq.value += 1;
});
const explicitPending = computed(() => pending.value.filter((value) => value !== ''));
const allSelected = computed(
  () =>
    options.value.length > 0 &&
    options.value.every((option) => explicitPending.value.includes(option)),
);
const summary = computed(() =>
  explicitPending.value.length ? explicitPending.value.join('、') : '请选择筛选值',
);
const needsValue = computed(() => filterNeedsValue(operator.value));
const usesRange = computed(() => current.value.operator === 'between');
// 字段或关联配置变化时，即使生效值相同，也要清空旧配置下的草稿。
const runtimeKey = computed(() =>
  JSON.stringify([
    props.widget.widgetId,
    current.value.configurationKey,
    current.value.operator,
    current.value.values,
  ]),
);

function commit(values: string[], nextOperator = current.value.operator): void {
  emit('change', { widgetId: props.widget.widgetId, values, operator: nextOperator });
}

function sameValues(left: string[], right: string[]): boolean {
  return (
    left.length === right.length &&
    [...left].sort().join('\u0000') === [...right].sort().join('\u0000')
  );
}

async function loadLinkedValuePage(value: string, page: number) {
  return loadDashboardFilterOptionPage({
    widget: props.widget,
    widgets: props.widgets,
    runtime: props.runtime,
    resolveDatasetId: props.resolveDatasetId,
    systemAppId: Math.trunc(props.systemAppId ?? 0),
    dashboardColumnId: Math.trunc(props.dashboardColumnId ?? 0),
    mode: props.dataQueryMode === 'published' ? 'published' : 'design',
    page,
    keyword: value,
  });
}

/** 只删除本次证明越界、且当前仍然选中的值，不用请求开始时的数组覆盖当前选择。 */
async function pruneLinkedSelection(isCurrent: () => boolean): Promise<void> {
  if (kind.value !== 'dropdown' || !usesOptions.value) return;
  const requestedValues = current.value.values.filter((value) => value !== '');
  const checked = await confirmCascadeSelection({
    readValues: () => current.value.values,
    isCurrent,
    loadValuePage: loadLinkedValuePage,
  });
  if (!checked || !isCurrent()) return;
  const kept = new Set(checked);
  const next = retainCascadeValues({
    currentValues: current.value.values,
    requestedValues,
    membership: Object.fromEntries(
      requestedValues.map((value) => [value, kept.has(value) ? 'present' : 'absent']),
    ),
  });
  if (sameValues(next, current.value.values)) return;
  withCascadeWrite(() => {
    emit('change', {
      widgetId: props.widget.widgetId,
      values: next,
      operator: current.value.operator,
    });
  });
}

watch(
  () => props.widget.widgetId,
  (widgetId, _previous, onCleanup) => {
    onCleanup(registerCascadeProbe(widgetId, (context) => pruneLinkedSelection(context.isCurrent)));
  },
  { immediate: true },
);

watch(
  () => filterConfigurationKey(props.widget),
  (_key, _previous, onCleanup) => {
    onCleanup(() => retireCascadeTask(props.widget.widgetId));
  },
  { immediate: true },
);

/** 选择、关闭弹层、回车和失焦可能先后触发，与当前生效值相同时不重复提交。 */
function submit(values: string[], nextOperator = operator.value, _force = false): void {
  const next = resolveFilterSubmit({
    currentOperator: current.value.operator,
    nextOperator,
    currentValues: current.value.values,
    nextValues: values,
  });
  if (!next) return;
  commit(next.values, next.operator);
}

watch(
  runtimeKey,
  () => {
    draftOperator.value = '';
    pending.value = [...current.value.values];
    keywordText.value =
      DROPDOWN_VALUE_MODES[current.value.operator] === 'keyword'
        ? (current.value.values[0] ?? '')
        : '';
  },
  { immediate: true },
);

function carriedValues(from: string, to: string, values: string[]): string[] {
  const source = DROPDOWN_VALUE_MODES[from];
  const target = DROPDOWN_VALUE_MODES[to];
  if (!source || !target) return [];
  if (source === target || (source === 'single' && target === 'multi')) return [...values];
  return source === 'multi' && target === 'single' && values.length === 1 ? [...values] : [];
}

function changeOperator(value: string): void {
  open.value = false;
  if (kind.value !== 'dropdown') {
    pending.value = [];
    commit([], value);
    return;
  }
  const carried = carriedValues(current.value.operator, value, current.value.values);
  draftOperator.value = value === current.value.operator ? '' : value;
  pending.value = carried;
  keywordText.value = DROPDOWN_VALUE_MODES[value] === 'keyword' ? (carried[0] ?? '') : '';
  submit(carried, value);
}

function submitKeyword(force: boolean): void {
  const text = keywordText.value.trim();
  submit(text ? [text] : [], operator.value, force);
}

function onKeywordEnter(event: KeyboardEvent): void {
  if (event.isComposing) return;
  submitKeyword(true);
}

function resetOptionKeyword(): void {
  if (keywordTimer) clearTimeout(keywordTimer);
  keywordTimer = null;
  keyword.value = '';
  if (appliedKeyword.value) appliedKeyword.value = '';
}

function selectSingle(value: string): void {
  open.value = false;
  resetOptionKeyword();
  pending.value = value ? [value] : [];
  submit(pending.value, operator.value, true);
}

function selectOption(value: string, checked: boolean): void {
  const selected = new Set(explicitPending.value);
  if (checked) selected.add(value);
  else selected.delete(value);
  pending.value = [...selected];
}

function toggleAll(checked: boolean): void {
  const selected = new Set(explicitPending.value);
  if (checked) options.value.forEach((option) => selected.add(option));
  else options.value.forEach((option) => selected.delete(option));
  pending.value = [...selected];
}

function closeOptions(): void {
  if (valueMode.value === 'multi') submit(explicitPending.value);
  resetOptionKeyword();
}

function onOptionScroll(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLElement) || optionsLoading.value || !optionHasMore.value) return;
  if (target.scrollTop + target.clientHeight < target.scrollHeight - 24) return;
  loadMoreOptions();
}

function changeVisibility(visible: boolean): void {
  if (open.value && !visible) closeOptions();
  open.value = visible;
  if (visible) syncOptionPanelLayout();
}

function changePart(part: number, event: Event): void {
  const input = event.target;
  if (!(input instanceof HTMLInputElement)) return;
  const values = usesRange.value ? [pending.value[0] || '', pending.value[1] || ''] : [''];
  values[part] = input.value;
  pending.value = values;
  commit(values);
}
</script>

<template>
  <div class="dashboard-filter" @click.stop>
    <strong class="dashboard-filter__label">{{ label }}</strong>
    <ElSelect
      :model-value="operator"
      :disabled="!fieldId"
      size="small"
      class="dashboard-filter__operator"
      aria-label="筛选条件"
      @update:model-value="changeOperator"
    >
      <ElOption
        v-for="item in operators"
        :key="item.value"
        :value="item.value"
        :label="item.label"
      />
    </ElSelect>
    <div class="dashboard-filter__control">
      <span v-if="!fieldId" class="dashboard-filter__hint">请先配置筛选字段</span>
      <span v-else-if="!needsValue" class="dashboard-filter__hint">无需填写筛选值</span>
      <input
        v-else-if="valueMode === 'keyword'"
        v-model="keywordText"
        type="text"
        aria-label="筛选关键词"
        placeholder="请输入关键词"
        @keydown.enter="onKeywordEnter"
        @blur="submitKeyword(false)"
      />
      <ElPopover
        v-else-if="kind === 'dropdown'"
        ref="popoverRef"
        :visible="open"
        trigger="click"
        transition="el-zoom-in-top"
        placement="bottom-start"
        :fallback-placements="['top-start']"
        :show-arrow="false"
        :offset="8"
        :width="optionPanelWidth"
        :popper-style="{
          minWidth: '0',
          boxSizing: 'border-box',
          padding: '12px',
          borderRadius: '8px',
        }"
        @before-enter="syncOptionPanelLayout"
        @update:visible="changeVisibility"
      >
        <template #reference>
          <button
            ref="selectRef"
            type="button"
            class="dashboard-filter__select"
            :class="{ 'is-placeholder': !explicitPending.length, 'is-open': open }"
            aria-label="选择筛选值"
            :title="summary"
          >
            <span>{{ summary }}</span>
            <ElIcon class="dashboard-filter__caret" aria-hidden="true">
              <ArrowDown />
            </ElIcon>
          </button>
        </template>
        <div class="dashboard-filter__options" @pointerdown.stop @click.stop>
          <ElInput
            v-model="keyword"
            class="dashboard-filter__search"
            clearable
            placeholder="搜索，多个关键词用空格隔开"
            aria-label="搜索筛选选项"
          />
          <ElCheckbox
            v-if="valueMode === 'multi'"
            class="dashboard-filter__select-all"
            :model-value="allSelected"
            :indeterminate="!allSelected && pending.some(Boolean)"
            :disabled="!options.length"
            @update:model-value="(value) => toggleAll(Boolean(value))"
          >
            全选
          </ElCheckbox>
          <button
            v-else-if="explicitPending.length"
            type="button"
            class="dashboard-filter__option is-clear"
            @click="selectSingle('')"
          >
            清空选择
          </button>
          <div class="dashboard-filter__option-list" @scroll="onOptionScroll">
            <template v-if="valueMode === 'multi'">
              <ElCheckbox
                v-for="option in options"
                :key="option"
                class="dashboard-filter__option-check"
                :model-value="explicitPending.includes(option)"
                @update:model-value="(value) => selectOption(option, Boolean(value))"
              >
                {{ option }}
              </ElCheckbox>
            </template>
            <template v-else>
              <button
                v-for="option in options"
                :key="option"
                type="button"
                class="dashboard-filter__option"
                :class="{ 'is-active': option === explicitPending[0] }"
                :title="option"
                @click="selectSingle(option)"
              >
                {{ option }}
              </button>
            </template>
            <span v-if="optionsLoading" class="dashboard-filter__hint">加载中...</span>
            <span v-else-if="optionsLoadError" class="dashboard-filter__hint" @click="retryOptions">
              {{ optionsLoadError }}，点击重试
            </span>
            <span v-else-if="!options.length" class="dashboard-filter__hint">
              {{ appliedKeyword ? '无匹配选项' : '暂无可选项' }}
            </span>
            <span v-else-if="!optionHasMore" class="dashboard-filter__hint">没有更多选项</span>
          </div>
        </div>
      </ElPopover>
      <template v-else>
        <input
          :type="kind === 'time' ? 'date' : 'number'"
          :value="pending[0] ?? ''"
          :aria-label="usesRange ? '范围起始值' : '筛选值'"
          :placeholder="usesRange ? '最小值' : '请输入筛选条件'"
          @change="changePart(0, $event)"
          @keydown.enter="changePart(0, $event)"
        />
        <template v-if="usesRange">
          <span class="dashboard-filter__sep">至</span>
          <input
            :type="kind === 'time' ? 'date' : 'number'"
            :value="pending[1] ?? ''"
            aria-label="范围结束值"
            placeholder="最大值"
            @change="changePart(1, $event)"
            @keydown.enter="changePart(1, $event)"
          />
        </template>
      </template>
    </div>
  </div>
</template>

<style scoped lang="scss">
/* 对齐原型最小尺寸：上行「字段名 + 条件」，下行整宽值控件。
   字段名跟随组件/主题字色；输入控件保持白底深字，保证可输入可读。 */
.dashboard-filter {
  display: grid;
  grid-template-columns: fit-content(60%) minmax(0, 1fr);
  grid-template-rows: auto minmax(26px, auto);
  align-content: center;
  gap: 4px 8px;
  width: 100%;
  min-width: 0;
  color: inherit;
  font-size: 11px;
  font-weight: 800;
}

.dashboard-filter__label {
  min-width: 0;
  overflow: hidden;
  color: inherit;
  font-size: 11px;
  font-weight: 800;
  line-height: 26px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-filter__operator {
  position: relative;
  z-index: 2;
  justify-self: end;
  width: max-content;
  min-width: 0;
  max-width: 100%;

  :deep(.el-select__wrapper) {
    min-height: 26px;
    height: 26px;
    padding: 0 8px;
    border: none !important;
    border-radius: 6px;
    box-shadow: none !important;
    background: transparent !important;
  }

  :deep(.el-select__wrapper.is-focused),
  :deep(.el-select__wrapper:hover) {
    border: none !important;
    box-shadow: none !important;
    background: transparent !important;
  }

  :deep(.el-select__selected-item),
  :deep(.el-select__placeholder) {
    color: inherit;
    font-size: 11px;
    font-weight: 800;
    text-align: right;
  }

  // 条件文字参与自然宽度计算，只有可用空间不足时才省略。
  :deep(.el-select__placeholder) {
    position: static;
    width: auto;
    transform: none;
  }

  :deep(.el-select__suffix),
  :deep(.el-select__caret),
  :deep(.el-select__icon),
  :deep(.el-icon) {
    color: inherit !important;
  }

  :deep(.el-select__caret) {
    font-size: 12px;
  }

  :deep(.el-select__caret svg),
  :deep(.el-icon svg) {
    color: inherit;
    fill: currentColor;
  }
}

.dashboard-filter__control {
  position: relative;
  z-index: 2;
  grid-column: 1 / -1;
  display: flex;
  align-items: center;
  gap: 4px;
  min-width: 0;
}

.dashboard-filter__control input,
.dashboard-filter__select {
  width: 100%;
  min-width: 0;
  height: 26px;
  padding: 0 8px;
  border: 1px solid #d8dee8;
  border-radius: 6px;
  background: #fff;
  color: #202938;
  font-size: 11px;
  font-weight: 700;
}

.dashboard-filter__control input {
  flex: 1;
}

.dashboard-filter__control input::placeholder {
  color: #8b95a7;
}

.dashboard-filter__select {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 6px;
  text-align: left;
  cursor: pointer;
}

.dashboard-filter__select.is-placeholder {
  color: #8b95a7;
  font-weight: 700;
}

.dashboard-filter__select:hover,
.dashboard-filter__select.is-open {
  border-color: var(--el-color-primary);
}

.dashboard-filter__select > span:first-child {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-filter__caret {
  flex: none;
  color: var(--el-text-color-regular, #606266);
  font-size: 12px;
  transition: transform var(--el-transition-duration);
}

.dashboard-filter__select.is-open > .dashboard-filter__caret {
  transform: rotate(180deg);
}

.dashboard-filter__sep {
  flex: none;
  color: inherit;
  opacity: 0.72;
  font-size: 12px;
  font-weight: 900;
}

.dashboard-filter__hint {
  color: inherit;
  opacity: 0.72;
  font-size: 11px;
  font-weight: 700;
}

.dashboard-filter__options,
.dashboard-filter__option-list {
  display: flex;
  flex-direction: column;
  align-items: stretch;
}

.dashboard-filter__options {
  gap: 6px;
  font-size: 12px;
}

.dashboard-filter__search {
  --el-input-height: 28px;
  --el-input-font-size: 12px;
}

.dashboard-filter__search :deep(.el-input__wrapper) {
  min-height: 28px;
  padding: 0 8px;
  border-radius: 6px;
}

.dashboard-filter__select-all {
  height: 28px;
  margin-right: 0;
  padding: 0 10px;
}

.dashboard-filter__option-list {
  gap: 2px;
  max-height: 240px;
  padding: 4px;
  overflow: hidden auto;
  scrollbar-gutter: stable;
}

.dashboard-filter__option-check {
  flex: none;
  box-sizing: border-box;
  min-height: 30px;
  height: auto;
  margin-right: 0;
  padding: 6px 10px;
  border-radius: 6px;
  transition:
    background-color 0.15s ease,
    box-shadow 0.15s ease;
}

.dashboard-filter__options :deep(.el-checkbox__label) {
  overflow: hidden;
  font-size: 12px;
  line-height: 18px;
  text-overflow: ellipsis;
}

.dashboard-filter__option {
  flex: none;
  box-sizing: border-box;
  min-height: 30px;
  overflow: hidden;
  padding: 6px 10px;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: var(--el-checkbox-text-color, #606266);
  font-size: 12px;
  font-weight: 400;
  line-height: 18px;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
  transition:
    background-color 0.15s ease,
    box-shadow 0.15s ease;
}

.dashboard-filter__option:hover,
.dashboard-filter__option:focus-visible,
.dashboard-filter__option-check:hover,
.dashboard-filter__option-check:focus-within {
  background: var(--el-fill-color-light, #f3f4f6);
  box-shadow: 0 2px 8px rgb(15 23 42 / 8%);
}

.dashboard-filter__option:focus-visible {
  outline: 2px solid var(--el-color-primary);
  outline-offset: -2px;
}

.dashboard-filter__option.is-active,
.dashboard-filter__option.is-clear {
  color: var(--el-color-primary);
}

.dashboard-filter__option.is-active {
  background: var(--el-color-primary-light-9);
}

.dashboard-filter__option.is-clear {
  font-size: 12px;
}
</style>
