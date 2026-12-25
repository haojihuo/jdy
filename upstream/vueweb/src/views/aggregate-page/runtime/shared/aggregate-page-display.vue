<script setup lang="ts">
import { computed, onActivated, onMounted, onUnmounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { fetchFormPublishEffectiveAccess } from '@/service/api/form-publish';
import AggregateTable from '../../components/aggregate-table.vue';
import {
  AGGREGATE_SCHEMA_UPDATED_EVENT,
  type AggregateSchemaUpdatedDetail,
  type AggregateSchemaView,
  getDraftSchema,
  getPublishedSchema,
} from '../../services/aggregate-api';
import {
  fetchAggregateOutputData,
  fetchAggregatePublishedData,
} from '../../services/data-factory-source';
import type { AggregateColumnRef, AggregateSchema } from '../../types/schema';

/**
 * 聚合页唯一预览/展示内容（模块内共用）。
 * CUBE 运行态、栏目预览、独立路由、模块入口等仅传参不同，渲染逻辑只维护此处。
 */
defineOptions({ name: 'AggregatePageDisplay' });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    nodeName?: string;
    /** 系统设置预览传 draft；CUBE 运行态传 published */
    schemaView?: AggregateSchemaView;
  }>(),
  {
    systemAppId: 0,
    columnId: 0,
    nodeName: '',
    schemaView: 'published',
  },
);

const loading = ref(false);
const dataLoading = ref(false);
const schema = ref<AggregateSchema | null>(null);
const loadError = ref('');

const columns = ref<AggregateColumnRef[]>([]);
const rows = ref<Array<Record<string, unknown>>>([]);
const total = ref(0);
const currentPage = ref(1);
const pageSize = ref(20);

/** jdy2-g5: published runtime —— 运行态非超管：已发布版 + 网关按查看人取数 */
const usePublishedData = ref(false);

let loadSeq = 0;
let dataSeq = 0;
let activatedOnce = false;

const hasValidScope = computed(() => props.systemAppId > 0 && props.columnId > 0);
const isDraftView = computed(() => props.schemaView === 'draft');
const unpublished = computed(
  () => !isDraftView.value && !schema.value && !loadError.value && hasValidScope.value,
);

const visibleColumns = computed(() => {
  const selected = schema.value?.selectedFields ?? [];
  return columns.value.filter((column) => selected.includes(column.name));
});

const showTable = computed(() => Boolean(schema.value?.source) && visibleColumns.value.length > 0);

const emptyTitle = computed(() => {
  if (!hasValidScope.value) return '缺少栏目信息';
  if (loadError.value) return '聚合页加载失败';
  if (unpublished.value) return '聚合页尚未发布';
  if (!schema.value?.source) return '尚未选择数据源';
  return '尚未选择展示字段';
});

const emptyHint = computed(() => {
  if (!hasValidScope.value) return '需要有效的系统与栏目主键后才能展示聚合页。';
  if (loadError.value) return loadError.value;
  if (unpublished.value) return '当前仅显示已发布版本。请先在系统设置中编辑并发布后再查看。';
  if (!schema.value?.source) {
    return isDraftView.value
      ? '请点击右上角「编辑」选择数据工厂输出表并保存。'
      : '该聚合页尚未配置数据源。';
  }
  return '请在编辑页勾选需要展示的字段。';
});

/** keepOnError：刷新失败时保留已展示的数据，只提示错误 */
async function loadOutputData(options: { keepOnError?: boolean } = {}): Promise<void> {
  const flowId = schema.value?.source?.flowId ?? 0;
  dataSeq += 1;
  const seq = dataSeq;
  if (flowId <= 0) {
    columns.value = [];
    rows.value = [];
    total.value = 0;
    return;
  }

  dataLoading.value = true;
  try {
    const data = usePublishedData.value
      ? await fetchAggregatePublishedData(
          { systemAppId: props.systemAppId, columnId: props.columnId },
          { page: currentPage.value, perPage: pageSize.value },
        )
      : await fetchAggregateOutputData(flowId, {
          page: currentPage.value,
          perPage: pageSize.value,
        });
    if (seq !== dataSeq) return;
    columns.value = data.columns;
    rows.value = data.rows;
    total.value = data.total;
  } catch (error) {
    if (seq !== dataSeq) return;
    const message = error instanceof Error ? error.message : '加载输出表数据失败';
    if (options.keepOnError) {
      ElMessage.error(message);
      return;
    }
    columns.value = [];
    rows.value = [];
    total.value = 0;
    loadError.value = message;
  } finally {
    if (seq === dataSeq) dataLoading.value = false;
  }
}

/** 数据工厂输出更新后重新取数：保留当前页，总页数变少时回到最后一页 */
async function refreshOutputData(): Promise<void> {
  if (loading.value || dataLoading.value || !schema.value?.source?.flowId) return;
  await loadOutputData({ keepOnError: true });
  const lastPage = Math.max(1, Math.ceil(total.value / pageSize.value));
  if (currentPage.value > lastPage) {
    currentPage.value = lastPage;
    await loadOutputData({ keepOnError: true });
  }
}

function onVisibilityChange(): void {
  if (document.visibilityState !== 'visible') return;
  refreshOutputData().catch(() => {});
}

async function loadSchema(): Promise<void> {
  loadSeq += 1;
  dataSeq += 1;
  const seq = loadSeq;
  dataLoading.value = false;
  schema.value = null;
  loadError.value = '';
  usePublishedData.value = false;
  columns.value = [];
  rows.value = [];
  total.value = 0;
  currentPage.value = 1;

  if (!hasValidScope.value) return;

  loading.value = true;
  try {
    const scope = { systemAppId: props.systemAppId, columnId: props.columnId };
    let next: AggregateSchema | null;
    if (isDraftView.value) {
      next = await getDraftSchema(scope, props.nodeName);
    } else {
      const access = await fetchFormPublishEffectiveAccess(props.systemAppId, props.columnId).catch(
        () => null,
      );
      usePublishedData.value = !access?.is_super_admin;
      next = access?.is_super_admin
        ? await getDraftSchema(scope, props.nodeName)
        : await getPublishedSchema(scope);
    }
    if (seq !== loadSeq) return;
    schema.value = next;
    if (next?.source?.flowId) await loadOutputData();
  } catch (error) {
    if (seq !== loadSeq) return;
    loadError.value = error instanceof Error ? error.message : '加载聚合页失败';
    schema.value = null;
  } finally {
    if (seq === loadSeq) loading.value = false;
  }
}

function onPageChange(page: number): void {
  currentPage.value = page;
  loadOutputData().catch(() => {});
}

function onSchemaUpdated(event: Event): void {
  const detail = (event as CustomEvent<AggregateSchemaUpdatedDetail>).detail;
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
  window.addEventListener(AGGREGATE_SCHEMA_UPDATED_EVENT, onSchemaUpdated);
  document.addEventListener('visibilitychange', onVisibilityChange);
});

// 首次激活与挂载同时发生，已由 watch 取过数，只在缓存后切回时刷新
onActivated(() => {
  if (!activatedOnce) {
    activatedOnce = true;
    return;
  }
  refreshOutputData().catch(() => {});
});

onUnmounted(() => {
  window.removeEventListener(AGGREGATE_SCHEMA_UPDATED_EVENT, onSchemaUpdated);
  document.removeEventListener('visibilitychange', onVisibilityChange);
});
</script>

<template>
  <div v-loading="loading" class="aggregate-page-display h-full min-h-0 flex flex-col">
    <template v-if="showTable">
      <div class="aggregate-page-display__toolbar">
        <ElButton
          class="aggregate-page-display__refresh"
          :icon="Refresh"
          :loading="dataLoading"
          aria-label="刷新"
          title="刷新"
          @click="refreshOutputData"
        />
      </div>
      <div class="min-h-0 flex-1">
        <AggregateTable
          :columns="visibleColumns"
          :rows="rows"
          :color-rules="schema?.colorRules ?? []"
          :density="schema?.tableDisplay.density ?? 'standard'"
          :align="schema?.tableDisplay.align ?? 'left'"
          :loading="dataLoading"
          empty-text="该输出表暂无数据"
        />
      </div>

      <section v-if="total > pageSize" class="list-pager" aria-label="分页">
        <span class="list-pager__total">共 {{ total }} 条</span>
        <ElPagination
          :current-page="currentPage"
          :page-size="pageSize"
          :total="total"
          layout="prev, pager, next, jumper"
          background
          class="list-pager__control"
          @current-change="onPageChange"
        />
      </section>
    </template>

    <div v-else-if="!loading" class="min-h-240px flex flex-1 items-center justify-center">
      <ElEmpty :description="emptyTitle">
        <template #description>
          <p class="m-0 text-15px text-[var(--el-text-color-primary)] font-500">
            {{ emptyTitle }}
          </p>
          <p
            v-if="emptyHint"
            class="mx-auto mt-6px max-w-420px text-13px text-[var(--el-text-color-secondary)] leading-relaxed"
          >
            {{ emptyHint }}
          </p>
        </template>
      </ElEmpty>
    </div>
  </div>
</template>

<style scoped lang="scss">
.aggregate-page-display {
  padding: 12px;
}

.aggregate-page-display__toolbar {
  display: flex;
  justify-content: flex-end;
  margin-bottom: 8px;
}

.aggregate-page-display__refresh {
  width: 32px;
  height: 32px;
  padding: 0;
  border: 1px solid var(--el-border-color);
  border-radius: var(--cube-ui-radius-sm);
  background: #fff;
  color: var(--el-text-color-regular);
  box-shadow: none;

  &:hover,
  &:focus {
    border-color: var(--el-color-primary-light-5);
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
}
</style>
