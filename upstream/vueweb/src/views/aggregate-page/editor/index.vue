<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { ArrowLeft } from '@element-plus/icons-vue';
import AggregateTable from '../components/aggregate-table.vue';
import {
  AGGREGATE_TABLE_ALIGN_OPTIONS,
  AGGREGATE_TABLE_DENSITY_OPTIONS,
} from '../constants/color-setting';
import { getDraftSchema, saveDraftSchema } from '../services/aggregate-api';
import {
  type AggregateDataSourceItem,
  fetchAggregateOutputData,
  listAggregateDataSources,
} from '../services/data-factory-source';
import {
  type AggregateColorRule,
  type AggregateColumnRef,
  type AggregateSchema,
  createEmptyAggregateSchema,
} from '../types/schema';
import { normalizeColorRules } from '../utils/color-rules';
import { isValidAggregateScope, readAggregateRouteContext } from '../utils/route-context';
// jdy2-audit: Z-110 Z-174 Z-177 import
import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';
import Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue';
import { useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';
import AggregateColorSettingEditor from './components/color-setting-editor.vue';
import AggregateFieldPicker from './components/field-picker.vue';
import AggregateSourcePicker from './components/source-picker.vue';

defineOptions({ name: 'AggregatePageEditor' });

/** 画布预览取数条数上限，避免一次性拉全表 */
const PREVIEW_ROW_LIMIT = 100;

const route = useRoute();
const router = useRouter();

const ctx = computed(() => readAggregateRouteContext(route.query));
const scope = computed(() => ({
  systemAppId: ctx.value.systemAppId,
  columnId: ctx.value.columnId,
}));

const schema = ref<AggregateSchema>(createEmptyAggregateSchema());
const savedSnapshot = ref('');
const loading = ref(false);
const saving = ref(false);

const sources = ref<AggregateDataSourceItem[]>([]);
const sourcesLoading = ref(false);

const outputColumns = ref<AggregateColumnRef[]>([]);
const outputRows = ref<Array<Record<string, unknown>>>([]);
const dataLoading = ref(false);
const dataError = ref('');

const expandedSections = ref<string[]>(['source']);

const hasUnsavedChanges = computed(() => JSON.stringify(schema.value) !== savedSnapshot.value);

// jdy2-audit: Z-110 aggregate leave guard
// 界面上显示「未保存」，但「返回」、侧栏、页签都直接跳走。savedSnapshot 为空表示还没加载完（或缺参），不拦。
useJdy2UnsavedGuard(
  () => isValidAggregateScope(scope.value) && savedSnapshot.value !== '' && hasUnsavedChanges.value,
  {
    confirmOnUpdate: (to, from) => {
      const next = readAggregateRouteContext(to.query);
      const current = readAggregateRouteContext(from.query);
      return next.systemAppId !== current.systemAppId || next.columnId !== current.columnId;
    },
  },
);
const canSave = computed(() => isValidAggregateScope(scope.value) && !loading.value);

/** 字段清单优先用最近一次取数结果，取数失败时回落到 schema 里的快照 */
const availableColumns = computed<AggregateColumnRef[]>(() =>
  outputColumns.value.length ? outputColumns.value : schema.value.columns,
);

const visibleColumns = computed(() =>
  availableColumns.value.filter((column) => schema.value.selectedFields.includes(column.name)),
);

const pageSubtitle = computed(() => {
  const source = schema.value.source;
  if (!source) return '将数据工厂输出表组织为运行端页面';
  return `数据源：${source.datasetName || source.tableName}`;
});

const previewEmptyText = computed(() => {
  if (dataError.value) return dataError.value;
  if (!schema.value.source) return '请先在右侧选择数据源';
  if (!visibleColumns.value.length) return '请至少选择一个字段';
  return '该输出表暂无数据';
});

function captureSnapshot(next: AggregateSchema): void {
  savedSnapshot.value = JSON.stringify(next);
}

async function loadSources(): Promise<void> {
  sourcesLoading.value = true;
  try {
    sources.value = await listAggregateDataSources();
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载数据源失败');
  } finally {
    sourcesLoading.value = false;
  }
}

/**
 * 拉取输出表字段与数据，并把字段勾选、颜色条件对齐到最新字段清单。
 * 数据流字段变动后，已失效的勾选与条件会在这里被清掉。
 * selectAllWhenEmpty 只在刚换数据源时开启；加载已保存配置时必须保留用户的勾选，哪怕为空。
 */
async function loadOutputData(
  flowId: number,
  options: { selectAllWhenEmpty?: boolean } = {},
): Promise<void> {
  if (flowId <= 0) {
    outputColumns.value = [];
    outputRows.value = [];
    return;
  }

  dataLoading.value = true;
  dataError.value = '';
  try {
    const data = await fetchAggregateOutputData(flowId, { perPage: PREVIEW_ROW_LIMIT });
    outputColumns.value = data.columns;
    outputRows.value = data.rows;

    schema.value.columns = data.columns;
    if (schema.value.source) {
      schema.value.source.datasetName = data.datasetName || schema.value.source.datasetName;
      schema.value.source.tableName = data.tableName || schema.value.source.tableName;
    }

    const names = new Set(data.columns.map((column) => column.name));
    const kept = schema.value.selectedFields.filter((name) => names.has(name));
    schema.value.selectedFields =
      !kept.length && options.selectAllWhenEmpty
        ? data.columns.map((column) => column.name)
        : data.columns.map((column) => column.name).filter((name) => kept.includes(name));

    syncColorRules();
  } catch (error) {
    outputColumns.value = [];
    outputRows.value = [];
    dataError.value = error instanceof Error ? error.message : '加载输出表数据失败';
  } finally {
    dataLoading.value = false;
  }
}

/** 条件只允许引用已勾选字段，字段取消勾选后对应条件一并清理 */
function syncColorRules(): void {
  schema.value.colorRules = normalizeColorRules(schema.value.colorRules, {
    availableColumns: visibleColumns.value,
  });
}

async function loadSchema(): Promise<void> {
  if (!isValidAggregateScope(scope.value)) return;

  loading.value = true;
  try {
    const loaded = await getDraftSchema(scope.value, ctx.value.nodeName);
    schema.value = loaded;
    captureSnapshot(loaded);
    if (loaded.source?.flowId) {
      await loadOutputData(loaded.source.flowId);
    }
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载聚合页配置失败');
  } finally {
    loading.value = false;
  }
}

async function onSelectSource(source: AggregateDataSourceItem): Promise<void> {
  if (schema.value.source?.flowId === source.flowId) return;

  schema.value.source = {
    flowId: source.flowId,
    datasetName: source.datasetName || source.name,
    tableName: source.tableName,
  };
  // 换表后字段与数据范围卡都不再适用，先清空再由取数结果重建
  schema.value.selectedFields = [];
  schema.value.colorRules = [];
  await loadOutputData(source.flowId, { selectAllWhenEmpty: true });
}

function onFieldsChange(names: string[]): void {
  schema.value.selectedFields = names;
  syncColorRules();
}

function onColorRulesChange(rules: AggregateColorRule[]): void {
  schema.value.colorRules = rules;
}

/**
 * 编辑器是独立路由，栏目配置页的子视图状态不会随 history 保留。
 * 回带 systemAppId 与 nodeId，让栏目配置页定位到来时的系统并选中当前栏目，而不是退回系统应用列表。
 */
function onBack(): void {
  const { systemAppId, nodeId } = ctx.value;

  if (systemAppId <= 0) {
    router.push({ name: 'basic-settings_cube-system' });
    return;
  }

  const query: Record<string, string> = { systemAppId: String(systemAppId) };
  if (nodeId) query.nodeId = nodeId;

  router.push({ name: 'basic-settings_cube-system', query });
}

async function onSave(): Promise<void> {
  if (!isValidAggregateScope(scope.value)) {
    ElMessage.warning('缺少系统或栏目主键，无法保存');
    return;
  }
  if (schema.value.source && !schema.value.selectedFields.length) {
    expandedSections.value = Array.from(new Set([...expandedSections.value, 'field']));
    ElMessage.warning('请至少选择一个展示字段后再保存');
    return;
  }

  saving.value = true;
  try {
    const saved = await saveDraftSchema(scope.value, schema.value);
    schema.value = saved;
    captureSnapshot(saved);
    ElMessage.success('聚合页已保存');
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '保存失败');
  } finally {
    saving.value = false;
  }
}

watch(
  () => [scope.value.systemAppId, scope.value.columnId] as const,
  () => {
    loadSchema().catch(() => {});
  },
);

onMounted(() => {
  loadSources().catch(() => {});
  loadSchema().catch(() => {});
});
</script>

<template>
  <div class="aggregate-page-editor h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">
    <!-- jdy2-audit: Z-174 Z-177 aggregate template：缺系统 / 栏目参数时盖住编辑器给引导；窄屏提示 -->
    <Jdy2MissingContext
      v-if="$route.name === 'aggregate-page_editor' && !isValidAggregateScope(scope)"
      title="无法打开聚合页编辑器"
      description="链接里缺少系统或栏目信息。请从「基础设置 → CUBE 系统 → 栏目配置」进入聚合页编辑。"
      back-text="返回 CUBE 系统设置"
      :back-to="{ name: 'basic-settings_cube-system' }"
    />
    <Jdy2DesktopOnly v-else name="聚合页编辑器" />
    <header
      class="flex shrink-0 flex-wrap items-center gap-x-12px gap-y-8px border-b border-[var(--el-border-color-lighter)] border-solid bg-[var(--el-bg-color)] px-16px py-12px"
    >
      <ElButton class="cube-subview-back-btn shrink-0" @click="onBack">
        <ElIcon class="mr-4px">
          <ArrowLeft />
        </ElIcon>
        返回栏目配置
      </ElButton>

      <div class="min-w-0 flex flex-col flex-1">
        <div class="flex items-center gap-6px">
          <span class="min-w-0 truncate text-14px font-600">
            {{ schema.pageName || ctx.nodeName || '未命名聚合页' }}
          </span>
          <span v-if="hasUnsavedChanges" class="aggregate-page-editor__dirty">未保存</span>
        </div>
        <span class="truncate text-12px text-[var(--el-text-color-secondary)]">
          {{ pageSubtitle }}
        </span>
      </div>

      <ElButton type="primary" :loading="saving" :disabled="!canSave" @click="onSave">
        保存
      </ElButton>
    </header>

    <div v-loading="loading" class="min-h-0 flex flex-1 gap-12px overflow-hidden p-12px">
      <section
        class="min-h-0 min-w-0 flex flex-col flex-1 overflow-hidden border border-[var(--el-border-color-lighter)] rounded-8px border-solid bg-[var(--el-bg-color)]"
      >
        <div
          class="flex shrink-0 items-center justify-between border-b border-[var(--el-border-color-lighter)] border-solid px-16px py-10px"
        >
          <strong class="text-14px">页面预览画布</strong>
          <span v-if="outputRows.length" class="text-12px text-[var(--el-text-color-secondary)]">
            预览前 {{ outputRows.length }} 行
          </span>
        </div>

        <div class="min-h-0 flex-1 p-12px">
          <AggregateTable
            :columns="visibleColumns"
            :rows="visibleColumns.length ? outputRows : []"
            :color-rules="schema.colorRules"
            :density="schema.tableDisplay.density"
            :align="schema.tableDisplay.align"
            :loading="dataLoading"
            :empty-text="previewEmptyText"
          />
        </div>
      </section>

      <aside
        class="min-h-0 w-360px flex flex-col shrink-0 overflow-hidden border border-[var(--el-border-color-lighter)] rounded-8px border-solid bg-[var(--el-bg-color)]"
      >
        <div
          class="shrink-0 border-b border-[var(--el-border-color-lighter)] border-solid px-16px py-10px"
        >
          <strong class="text-14px">属性</strong>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto px-16px py-12px">
          <ElForm label-position="top">
            <ElFormItem label="聚合表名称">
              <ElInput v-model="schema.pageName" placeholder="请输入聚合表名称" maxlength="64" />
            </ElFormItem>
          </ElForm>

          <ElCollapse v-model="expandedSections">
            <ElCollapseItem name="source" title="选择数据源">
              <AggregateSourcePicker
                :sources="sources"
                :active-flow-id="schema.source?.flowId ?? 0"
                :loading="sourcesLoading"
                @select="onSelectSource"
              />
            </ElCollapseItem>

            <ElCollapseItem name="field">
              <template #title>
                <div class="w-full flex items-center justify-between pr-8px">
                  <span>字段选择</span>
                  <span class="text-12px text-[var(--el-text-color-secondary)]">
                    {{ schema.selectedFields.length }}/{{ availableColumns.length }}
                  </span>
                </div>
              </template>
              <AggregateFieldPicker
                :columns="availableColumns"
                :model-value="schema.selectedFields"
                @update:model-value="onFieldsChange"
              />
            </ElCollapseItem>

            <ElCollapseItem name="color">
              <template #title>
                <div class="w-full flex items-center justify-between pr-8px">
                  <span>数据颜色设置</span>
                  <span
                    v-if="schema.colorRules.length"
                    class="text-12px text-[var(--el-text-color-secondary)]"
                  >
                    {{ schema.colorRules.length }} 个数据范围
                  </span>
                </div>
              </template>
              <AggregateColorSettingEditor
                :columns="visibleColumns"
                :model-value="schema.colorRules"
                @update:model-value="onColorRulesChange"
              />
            </ElCollapseItem>

            <ElCollapseItem name="display" title="表格显示">
              <ElForm label-position="top">
                <ElFormItem label="表格密度">
                  <ElSegmented
                    v-model="schema.tableDisplay.density"
                    :options="AGGREGATE_TABLE_DENSITY_OPTIONS"
                    size="small"
                    class="w-full"
                  />
                </ElFormItem>
                <ElFormItem label="对齐方式" class="mb-0!">
                  <ElSegmented
                    v-model="schema.tableDisplay.align"
                    :options="AGGREGATE_TABLE_ALIGN_OPTIONS"
                    size="small"
                    class="w-full"
                  />
                </ElFormItem>
              </ElForm>
            </ElCollapseItem>
          </ElCollapse>
        </div>
      </aside>
    </div>
  </div>
</template>

<style scoped lang="scss">
.aggregate-page-editor__dirty {
  flex-shrink: 0;
  padding: 1px 6px;
  border-radius: 4px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
  font-size: 12px;
}

:deep(.el-collapse-item__header) {
  font-size: 14px;
  font-weight: 600;
}
</style>
