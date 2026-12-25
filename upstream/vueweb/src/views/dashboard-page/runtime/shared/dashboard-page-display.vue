<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useFullscreen } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import { fetchFormPublishEffectiveAccess } from '@/service/api/form-publish';
import { commitDashboardFilterChange } from '../../utils/cascade-selection';
import type { DashboardFilterChange, DashboardFilterState } from '../../utils/filter';
import {
  DASHBOARD_SCHEMA_UPDATED_EVENT,
  type DashboardSchemaUpdatedDetail,
  getDraftSchema,
  getPublishedSchema,
} from '../../services/dashboard-api';
import {
  type DashboardSchema,
  type DashboardSchemaView,
  type DashboardWidget,
  resolveDashboardThemeSurface,
} from '../../types/schema';
import DashboardWidgetPlaceholder from '../../components/widget-placeholder.vue';
import { calcCanvasRows, rowsToPx } from '../../utils/grid-layout';
import { dataScopeNote } from '../../utils/jdy2-data-scope'; // jdy2-xj

defineOptions({ name: 'DashboardPageDisplay' });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    nodeName?: string;
    /** 系统设置预览传 draft；CUBE 运行态传 published */
    schemaView?: DashboardSchemaView;
  }>(),
  {
    systemAppId: 0,
    columnId: 0,
    nodeName: '',
    schemaView: 'published',
  },
);

const loading = ref(false);
const fullscreenTarget = ref<HTMLElement | null>(null);
const { enter, exit, isFullscreen, isSupported } = useFullscreen(fullscreenTarget);
const showFullscreenExit = ref(false);
const filterRuntime = ref<DashboardFilterState>({});
const schema = ref<DashboardSchema | null>(null);
const canvasBackground = computed(
  () => resolveDashboardThemeSurface(schema.value?.globalSettings).canvasBackground,
);
const loadError = ref('');
/** CUBE 展示页中，超管可直接查看最新草稿；其他人只能查看已发布版本。 */
const runtimeUsesDraft = ref(false);
let loadSeq = 0;

const hasValidScope = computed(() => props.systemAppId > 0 && props.columnId > 0);
const widgetCount = computed(() => schema.value?.widgets.length ?? 0);
const widgets = computed(() => schema.value?.widgets ?? []);
const isDraftView = computed(() => props.schemaView === 'draft');
const unpublished = computed(
  () =>
    !isDraftView.value &&
    !runtimeUsesDraft.value &&
    !schema.value &&
    !loadError.value &&
    hasValidScope.value,
);
const showEmptyWidgets = computed(() => Boolean(schema.value) && widgetCount.value === 0);
const canvasRows = computed(() => calcCanvasRows(widgets.value));
const canvasMinHeight = computed(() => `${rowsToPx(canvasRows.value)}px`);

const emptyTitle = computed(() => {
  if (!hasValidScope.value) return '缺少栏目信息';
  if (loadError.value) return '仪表盘加载失败';
  if (unpublished.value) return '仪表盘尚未发布';
  if (showEmptyWidgets.value) return '请添加组件';
  return props.nodeName || schema.value?.pageName || '仪表盘';
});

const emptyHint = computed(() => {
  if (!hasValidScope.value) return '需要有效的系统与栏目主键后才能展示仪表盘。';
  if (loadError.value) return loadError.value;
  if (unpublished.value) return '当前仅显示已发布版本。请先在系统设置中编辑并发布后再查看。';
  if (showEmptyWidgets.value) {
    return isDraftView.value
      ? '当前没有组件。请点击右上角「编辑」添加组件并保存草稿。'
      : '已发布的仪表盘暂无组件。';
  }
  return '';
});

async function loadSchema(): Promise<void> {
  loadSeq += 1;
  const seq = loadSeq;
  schema.value = null;
  filterRuntime.value = {};
  loadError.value = '';
  runtimeUsesDraft.value = isDraftView.value;

  if (!hasValidScope.value) return;

  loading.value = true;
  try {
    const scope = { systemAppId: props.systemAppId, columnId: props.columnId };
    if (!isDraftView.value) {
      const access = await fetchFormPublishEffectiveAccess(props.systemAppId, props.columnId).catch(
        () => null,
      );
      runtimeUsesDraft.value = access?.is_super_admin === true;
    }
    const next = runtimeUsesDraft.value
      ? await getDraftSchema(scope, props.nodeName)
      : await getPublishedSchema(scope);
    if (seq !== loadSeq) return;
    schema.value = next;
  } catch (error) {
    if (seq !== loadSeq) return;
    loadError.value = error instanceof Error ? error.message : '加载仪表盘失败';
    schema.value = null;
  } finally {
    if (seq === loadSeq) loading.value = false;
  }
}

function onSchemaUpdated(event: Event): void {
  const detail = (event as CustomEvent<DashboardSchemaUpdatedDetail>).detail;
  if (!detail) return;
  if (detail.systemAppId !== props.systemAppId || detail.columnId !== props.columnId) return;
  if (detail.view !== props.schemaView) return;
  loadSchema().catch(() => {});
}

watch(
  () => [props.systemAppId, props.columnId, props.schemaView, props.nodeName] as const,
  () => {
    loadSchema().catch(() => {});
  },
  { immediate: true },
);

onMounted(() => {
  window.addEventListener(DASHBOARD_SCHEMA_UPDATED_EVENT, onSchemaUpdated);
});

onUnmounted(() => {
  window.removeEventListener(DASHBOARD_SCHEMA_UPDATED_EVENT, onSchemaUpdated);
});

function widgetStyle(widget: DashboardWidget) {
  const themeSurface = resolveDashboardThemeSurface(schema.value?.globalSettings);
  const customRadius = Number(widget.style?.borderRadius);
  let radius = schema.value?.globalSettings.widgetRadius ?? 8;
  if (themeSurface.preset) {
    radius = themeSurface.widgetRadius;
  } else if (Number.isFinite(customRadius)) {
    radius = customRadius;
  }
  return {
    gridColumn: `${widget.position.x + 1} / span ${widget.position.w}`,
    gridRow: `${widget.position.y + 1} / span ${widget.position.h}`,
    borderRadius: `${radius}px`,
  };
}

function onFilterChange(payload: DashboardFilterChange): void {
  commitDashboardFilterChange(schema.value?.widgets ?? [], filterRuntime.value, payload);
}

function onFullscreenMouseMove(event: MouseEvent): void {
  const next = isFullscreen.value && event.clientY <= 72;
  if (showFullscreenExit.value !== next) showFullscreenExit.value = next;
}

watch(isFullscreen, (fullscreen) => {
  if (!fullscreen) showFullscreenExit.value = false;
});

async function enterFullscreen(): Promise<void> {
  if (!isSupported.value) {
    ElMessage.warning('当前浏览器不支持全屏展示');
    return;
  }
  try {
    await enter();
  } catch {
    ElMessage.error('进入全屏失败，请重新点击');
  }
}

defineExpose({ enterFullscreen });
</script>

<template>
  <div
    ref="fullscreenTarget"
    v-loading="loading"
    class="dashboard-page-display"
    :class="{ 'is-dashboard-fullscreen': isFullscreen }"
    :style="{ background: canvasBackground }"
    element-loading-text="加载中..."
    element-loading-background="rgba(255, 255, 255, 0.72)"
    @mousemove.passive="onFullscreenMouseMove"
  >
    <button
      v-if="isFullscreen && showFullscreenExit"
      type="button"
      class="dashboard-page-display__fullscreen-exit"
      title="退出全屏"
      aria-label="退出全屏"
      @click="exit"
    >
      <SvgIcon local-icon="common-fullscreen-exit" />
    </button>
    <div v-if="schema && widgetCount > 0" class="dashboard-page-display__canvas">
      <p class="dashboard-page-display__scope">{{ dataScopeNote(schema.globalSettings) }}</p>
      <div
        class="dashboard-page-display__grid"
        :style="{
          minHeight: canvasMinHeight,
          background: canvasBackground,
        }"
      >
        <div
          v-for="widget in widgets"
          :key="widget.widgetId"
          class="dashboard-page-display__widget"
          :style="widgetStyle(widget)"
        >
          <DashboardWidgetPlaceholder
            :widget="widget"
            :page-widgets="widgets"
            :filter-runtime="filterRuntime"
            :system-app-id="systemAppId"
            :dashboard-column-id="columnId"
            :data-query-mode="runtimeUsesDraft ? 'design' : 'published'"
            :query-refresh-sec="
              schema?.globalSettings.autoRefresh ? schema.globalSettings.refreshInterval : 0
            "
            :global-settings="schema?.globalSettings"
            :show-config-hints="isDraftView"
            readonly
            @filter-change="onFilterChange"
          />
        </div>
      </div>
    </div>
    <ElEmpty v-else class="dashboard-page-display__empty" :description="emptyTitle">
      <p class="dashboard-page-display__hint">{{ emptyHint }}</p>
    </ElEmpty>
  </div>
</template>

<style scoped lang="scss">
.dashboard-page-display {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  justify-content: flex-start;
  width: 100%;
  // 用 min-height 而不是 height:100%，背景才能跟着内容变高；
  // 否则父级滚动时下面露出白底，看起来像背景「拼接缺一块」。
  min-height: max(320px, 100%);
  padding: 16px 16px 24px;
  background: var(--el-bg-color);
}

.dashboard-page-display:fullscreen,
.dashboard-page-display.is-dashboard-fullscreen {
  width: 100vw;
  height: 100vh;
  min-height: 100vh;
  overflow: auto;
}

.dashboard-page-display__fullscreen-exit {
  position: fixed;
  z-index: 3000;
  top: 16px;
  right: 16px;
  display: grid;
  width: 36px;
  height: 36px;
  place-items: center;
  border: 1px solid rgb(255 255 255 / 35%);
  border-radius: 8px;
  color: #fff;
  background: rgb(15 23 42 / 72%);
  box-shadow: 0 6px 18px rgb(15 23 42 / 20%);
  cursor: pointer;

  &:hover {
    background: rgb(15 23 42 / 88%);
  }
}

.dashboard-page-display__canvas,
.dashboard-page-display__empty {
  width: 100%;
  margin: 0;
}

.dashboard-page-display__canvas {
  // 运行态铺满主栏宽度，避免两侧露出父级白底形成「拼接」感
  max-width: none;
}

.dashboard-page-display__scope {
  margin: 0 0 8px;
  font-size: 12px;
  line-height: 1.5;
  color: #8390a5; // 深浅两种画布上都看得清
}

.dashboard-page-display__grid {
  display: grid;
  width: 100%;
  grid-template-columns: repeat(60, minmax(0, 1fr));
  grid-auto-rows: 10px;
  gap: 1px;
  background: transparent;
}

.dashboard-page-display__widget {
  min-width: 0;
  min-height: 0;
}

.dashboard-page-display__hint {
  margin: 8px 0 0;
  max-width: 420px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  text-align: center;
}
</style>
