<script setup lang="ts">
import '@/views/basic-settings/data-factory/style.css';
import { computed, ref, useTemplateRef, watch } from 'vue';
import { useElementSize } from '@vueuse/core';
import { ElAlert, ElButton, ElEmpty, ElSegmented, ElTag } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import type { AiStudioDataFlowDetail, AiStudioDataFlowSummary } from '@/service/api/ai-studio';
import { fetchStudioDataFlow } from '@/service/api/ai-studio';
import DesignerCanvas from '@/views/basic-settings/data-factory/components/designer/shell/DesignerCanvas.vue';
import { useFlowDesignerStore } from '@/views/basic-settings/data-factory/stores/flowDesigner';
import type { FlowNode } from '@/views/basic-settings/data-factory/types/flow';
import {
  computeFlowCanvasBounds,
  computeFlowEdgeLines,
  displayNodeTitle,
  nodeCanvasSubtitle,
} from '@/views/basic-settings/data-factory/utils/flowCanvasView';

defineOptions({ name: 'AiStudioDataFlowCanvas' });

const props = defineProps<{
  /** 当前这张表单挂着的报表，带上它在 view.data_flows 里的下标 */
  flows: Array<{ index: number; summary: AiStudioDataFlowSummary }>;
  sessionId: number;
  /** 选区里的版式 code，空串表示这一页没被选中 */
  selectedFlowCode: string;
  /** 选区里的节点 client_id */
  selectedNodeIds: string[];
}>();

const emit = defineEmits<{
  (e: 'select', flowCode: string, nodeIds: string[]): void;
}>();

/**
 * 直接复用数据工厂设计器的画布和它的 store。
 *
 * store 是个单例，但设计器和工作台是两个路由，不会同时挂着，而且设计器进页面
 * 第一件事就是 applyLoadedFlow / resetToNewFlow 覆盖一遍，所以借它渲染预览脏不到
 * 真正的编辑态。换来的是用户在这里看到的节点卡片、连线、配色，和他发布后进数据
 * 工厂看到的完全一样 —— 不然就得再养一套画布，两边迟早对不上。
 */
const store = useFlowDesignerStore();

const active = ref(0);
const detail = ref<AiStudioDataFlowDetail | null>(null);
const loading = ref(false);
const loadError = ref('');
let loadSeq = 0;

const current = computed(() => props.flows[active.value] ?? null);

const tabOptions = computed(() =>
  props.flows.map((item, index) => ({ label: item.summary.name, value: index })),
);

/** 整张画布不在摘要里，翻到哪条拉哪条；seq 挡掉切太快时晚到的旧响应 */
async function load(): Promise<void> {
  loadSeq += 1;
  const seq = loadSeq;
  detail.value = null;
  loadError.value = '';
  store.resetToNewFlow();

  const target = current.value;
  if (!target) return;

  loading.value = true;
  try {
    const result = await fetchStudioDataFlow(props.sessionId, target.index);
    if (seq !== loadSeq) return;
    detail.value = result;
    store.applyLoadedFlow({
      flow_name: result.name,
      nodes: result.data.nodes,
      edges: result.data.edges,
    });
    if (props.selectedFlowCode === target.summary.pattern_code) {
      store.selectNode(props.selectedNodeIds[0] ?? null);
    }
  } catch (error) {
    if (seq !== loadSeq) return;
    loadError.value = resolveAiError(error, '数据流载入失败');
  } finally {
    if (seq === loadSeq) loading.value = false;
  }
}

/** 换表单时列表整个换掉，原来的下标可能越界 */
watch(
  () => props.flows,
  async (list) => {
    if (active.value >= list.length) active.value = 0;
    await load();
  },
  { immediate: true },
);

watch(active, async () => {
  if (current.value) emit('select', current.value.summary.pattern_code, []);
  await load();
});

watch(
  () => [props.selectedFlowCode, props.selectedNodeIds] as const,
  ([code, ids]) => {
    if (!detail.value) return;
    // 选区被清掉（切页签、指令发完）或者指到别条流了，画布上的高亮就该松开
    const mine = code !== '' && code === current.value?.summary.pattern_code;
    store.selectNode(mine ? (ids[0] ?? null) : null);
  },
);

function onNodeClick(nodeId: string): void {
  const code = current.value?.summary.pattern_code ?? '';
  if (code === '') return;
  const next = store.selectedNodeId === nodeId ? [] : [nodeId];
  emit('select', code, next);
}

// ---------- 画布的只读装配 ----------

const bounds = computed(() => computeFlowCanvasBounds(store.nodes));

const edgeLayerBox = computed(() => ({
  left: bounds.value.minX,
  top: bounds.value.minY,
  width: bounds.value.width,
  height: bounds.value.height,
}));

const edgeLines = computed(() =>
  computeFlowEdgeLines(store.nodes, store.edges, edgeLayerBox.value),
);

const stageRef = useTemplateRef<HTMLElement>('stage');
const stageSize = useElementSize(stageRef);

/**
 * 只读画布没有缩放条也不能拖，所以整张图必须一次摆得下。
 *
 * 一条流是六个节点横着排，宽 1500px 上下；工作台左边还占着对话栏，右边又切了
 * 300px 检视，剩的宽度装不下原始尺寸。这里按容器算一个贴合比例 —— 缩到 0.4
 * 以下就看不清字了，宁可右边裁掉一点。
 */
const zoom = computed(() => {
  const w = stageSize.width.value;
  const h = stageSize.height.value;
  if (w < 1 || h < 1) return 1;
  return Math.min(1, Math.max(0.4, Math.min(w / bounds.value.width, h / bounds.value.height)));
});

/** bounds 自带 80px 留白，把它的左上角对到容器左上角就有边距了 */
const viewportTransform = computed(() => ({
  transform: `translate(${-bounds.value.minX * zoom.value}px, ${-bounds.value.minY * zoom.value}px) scale(${zoom.value})`,
}));

const hoveredEdgeId = ref<string | null>(null);

/** 画布靠这两个决定要不要画连接点。只读画布上它们只是装饰，规则照抄设计器 */
function canNodeHaveSource(type: string): boolean {
  return type !== 'output';
}

function canNodeHaveTarget(type: string): boolean {
  return type !== 'input';
}

// ---------- 右侧检视 ----------

const KIND_LABELS: Record<string, string> = { report: '报表', alert: '预警' };

const SCHEDULE_LABELS: Record<string, string> = {
  every_5m: '每 5 分钟刷新',
  every_10m: '每 10 分钟刷新',
  every_30m: '每 30 分钟刷新',
  hourly: '每小时刷新',
  daily_1: '每天刷新一次',
  daily_2: '每天刷新两次',
  weekly_mon_1: '每周一刷新',
};

const FILTER_OP_LABELS: Record<string, string> = {
  '=': '等于',
  '!=': '不等于',
  '>': '大于',
  '>=': '大于等于',
  '<': '小于',
  '<=': '小于等于',
  LIKE: '包含',
  'NOT LIKE': '不包含',
  'IS NULL': '为空',
  'IS NOT NULL': '不为空',
  IN: '属于',
  'NOT IN': '不属于',
};

const AGG_FUNC_LABELS: Record<string, string> = {
  count: '计数',
  count_distinct: '去重计数',
  sum: '求和',
  avg: '平均',
  max: '最大值',
  min: '最小值',
  var_samp: '方差',
  stddev_samp: '标准差',
  median: '中位数',
};

type ConfigRow = { label: string; value: string };

function rows(value: unknown): Record<string, unknown>[] {
  return Array.isArray(value)
    ? (value.filter((v) => v && typeof v === 'object') as Record<string, unknown>[])
    : [];
}

function str(row: Record<string, unknown>, key: string): string {
  const value = row[key];
  return typeof value === 'string' || typeof value === 'number' ? String(value) : '';
}

type NodeDetail = { title: string; hint: string; rows: ConfigRow[] };

/** 列设置节点：哪些列是原样带下来的，哪些是算出来的 */
function describeColumns(config: Record<string, unknown>): ConfigRow[] {
  const list: ConfigRow[] = [];

  for (const column of rows(config.selected_fields)) {
    const code = str(column, 'field_code');
    const name = str(column, 'name');
    list.push({
      label: name || code,
      value: name === code || code === '' ? '原样带下来' : `取自 ${code}`,
    });
  }

  for (const formula of rows(config.formula_fields)) {
    list.push({ label: str(formula, 'name'), value: str(formula, 'expression') });
  }

  return list;
}

function describeConditions(config: Record<string, unknown>): ConfigRow[] {
  return rows(config.row_filter_conditions).map((condition) => {
    const op = str(condition, 'operator');
    return {
      label: str(condition, 'fieldName') || str(condition, 'fieldCode'),
      value: `${FILTER_OP_LABELS[op] ?? op} ${str(condition, 'value')}`.trim(),
    };
  });
}

function describeAggregate(config: Record<string, unknown>): ConfigRow[] {
  const groups = rows(config.groupFields).map((group) => ({
    label: '按…分组',
    value: str(group, 'fieldName') || str(group, 'fieldCode'),
  }));

  const metrics = rows(config.metrics).map((metric) => {
    const func = str(metric, 'aggregateFunc');
    const column = str(metric, 'fieldName') || str(metric, 'fieldCode');
    return {
      label: str(metric, 'aliasName'),
      value: `${AGG_FUNC_LABELS[func] ?? func}（${column}）`,
    };
  });

  return [...groups, ...metrics];
}

/**
 * 把节点 config 翻成人话。
 *
 * 直接把 JSON 摊给用户看等于没说 —— 他要判断的是「这张表是不是按我想的算的」，
 * 而不是 fieldCode 和 aliasCode 长什么样。每种节点只讲它真正决定的那几件事。
 */
const DESCRIBERS: Record<
  string,
  (config: Record<string, unknown>, formName: string) => NodeDetail
> = {
  input: (config, formName) => ({
    title: '数据输入',
    hint: `从表单「${formName}」取数。发布时会自动在数据工厂注册这张表单的数据源。`,
    rows: [
      {
        label: '取的字段',
        value: `${Array.isArray(config.select_field_codes) ? config.select_field_codes.length : 0} 列`,
      },
    ],
  }),

  field: (config) => ({
    title: '列设置',
    hint: '决定这张表有哪些列、哪几列是算出来的。下游的筛选和分组引用的就是这里的列名。',
    rows: describeColumns(config),
  }),

  row_filter: (config) => ({
    title: '数据筛选',
    hint: `只留下${str(config, 'row_filter_logic') === 'OR' ? '满足任意一条' : '同时满足'}下面条件的数据。`,
    rows: describeConditions(config),
  }),

  aggregate: (config) => ({
    title: '聚合计算',
    hint: '按分组列合并数据，每组算出下面这些指标。',
    rows: describeAggregate(config),
  }),

  output: (config) => ({
    title: '结果输出',
    hint: '算完存成一张数据集，仪表盘和图表都从它取数。',
    rows: [
      { label: '数据集', value: str(config, 'output_dataset_name') },
      {
        label: '列',
        value: (Array.isArray(config.output_visible_fields) ? config.output_visible_fields : [])
          .map(String)
          .join('、'),
      },
    ],
  }),
};

// filter 和 field 是同一种节点（数据工厂里叫「数据清洗」），配置形状一样
DESCRIBERS.filter = DESCRIBERS.field;

const nodeDetail = computed<NodeDetail>(() => {
  const node = store.selectedNode;
  if (!node) return { title: '', hint: '', rows: [] };

  const describe = DESCRIBERS[node.type];
  if (!describe) return { title: nodeCanvasSubtitle(node as FlowNode), hint: '', rows: [] };

  return describe(node.config as Record<string, unknown>, detail.value?.form_name ?? '');
});

const NODE_TYPE_LABELS: Record<string, string> = {
  input: '取数',
  field: '列设置',
  filter: '列设置',
  clean: '数据清洗',
  row_filter: '筛选',
  dedupe: '去重',
  aggregate: '聚合',
  join: '关联',
  union: '合并',
  output: '输出',
};

/**
 * 这张报表是怎么算出来的，一步一行。
 *
 * 画布上虽然画着同样的链条，但节点卡片上只有名字。用户想确认「它到底有没有按
 * 部门分组」时，与其让他一个个点开节点，不如先把整条算法摊成一句句话。
 */
const stepRows = computed(() =>
  (detail.value?.data.nodes ?? []).map((node, index) => ({
    id: node.client_id,
    order: index + 1,
    kind: NODE_TYPE_LABELS[node.type] ?? node.type,
    title: node.name || NODE_TYPE_LABELS[node.type] || node.type,
  })),
);

const slotRows = computed(() =>
  Object.entries(detail.value?.slots ?? {}).map(([slot, spec]) => ({
    slot,
    label: spec.label ?? slot,
    code: spec.code ?? '',
  })),
);

const isSelected = computed(
  () =>
    props.selectedFlowCode !== '' && props.selectedFlowCode === current.value?.summary.pattern_code,
);
</script>

<template>
  <div class="ai-df df-theme h-full min-h-0 flex overflow-hidden">
    <div class="min-w-0 flex flex-col flex-1 overflow-hidden">
      <ElEmpty
        v-if="!flows.length"
        class="m-auto"
        description="这张表单没有数据工厂报表"
        :image-size="70"
      />

      <template v-else>
        <div
          class="flex shrink-0 flex-wrap items-center gap-2 border-b border-[var(--el-border-color-lighter)] border-solid bg-[var(--el-bg-color)] px-3 py-2"
        >
          <ElSegmented
            v-if="flows.length > 1"
            v-model="active"
            :options="tabOptions"
            size="small"
          />
          <span v-else class="min-w-0 truncate text-13px font-600">
            {{ current?.summary.name }}
          </span>

          <ElTag
            size="small"
            effect="plain"
            :type="current?.summary.kind === 'alert' ? 'warning' : 'info'"
          >
            {{ KIND_LABELS[current?.summary.kind ?? 'report'] }}
          </ElTag>
          <ElTag size="small" effect="plain">
            {{ SCHEDULE_LABELS[current?.summary.schedule ?? ''] ?? current?.summary.schedule }}
          </ElTag>

          <ElButton
            class="ml-auto"
            size="small"
            :type="isSelected ? 'primary' : 'default'"
            :plain="!isSelected"
            @click="emit('select', isSelected ? '' : (current?.summary.pattern_code ?? ''), [])"
          >
            {{ isSelected ? '已选中这条报表' : '选中这条报表去修改' }}
          </ElButton>
        </div>

        <ElAlert
          v-if="loadError"
          type="error"
          :closable="false"
          show-icon
          class="m-3 mb-0 shrink-0"
        >
          {{ loadError }}
        </ElAlert>

        <p class="m-0 shrink-0 px-3 pb-1 pt-2 text-12px text-[var(--el-text-color-secondary)]">
          这就是发布后数据工厂里的那张图，数据从左往右算。点节点看它做了什么；
          要换统计口径、改算法，选中之后在左侧对话里说。
        </p>

        <div
          ref="stage"
          v-loading="loading"
          class="ai-df__stage min-h-0 flex flex-1 overflow-hidden"
        >
          <DesignerCanvas
            v-if="detail"
            v-model:hovered-edge-id="hoveredEdgeId"
            class="ai-df__canvas"
            :is-panning="false"
            :placement-node-type="null"
            :viewport-transform="viewportTransform"
            :edge-layer-box="edgeLayerBox"
            :persisted-edge-lines="edgeLines"
            :transient-edge-line="null"
            :selected-edge-id="null"
            :drag-link-from-id="null"
            :drag-link-to-id="null"
            :zoom="zoom"
            connect-error=""
            validation-message=""
            :display-node-title="displayNodeTitle"
            :node-canvas-subtitle="nodeCanvasSubtitle"
            :can-node-have-target="canNodeHaveTarget"
            :can-node-have-source="canNodeHaveSource"
            :can-start-link="() => false"
            @node-click="onNodeClick"
          />
        </div>
      </template>
    </div>

    <aside class="ai-inspector w-300px shrink-0">
      <div class="ai-inspector__head shrink-0 px-3 py-2.5 text-13px font-600">
        {{ store.selectedNode ? '节点信息' : '报表信息' }}
      </div>

      <div v-if="current" class="min-h-0 flex-1 overflow-y-auto p-3 text-13px">
        <template v-if="store.selectedNode">
          <dl class="ai-inspector__list m-0">
            <dt>节点</dt>
            <dd>{{ displayNodeTitle(store.selectedNode) }}</dd>
            <dt>类型</dt>
            <dd>{{ nodeDetail.title }}</dd>
          </dl>

          <p
            v-if="nodeDetail.hint"
            class="m-0 mt-2 text-12px text-[var(--el-text-color-secondary)] leading-relaxed"
          >
            {{ nodeDetail.hint }}
          </p>

          <template v-if="nodeDetail.rows.length">
            <div class="ai-inspector__section">这个节点做了什么</div>
            <dl class="ai-inspector__list ai-inspector__list--wide m-0">
              <template v-for="(row, index) in nodeDetail.rows" :key="`${row.label}-${index}`">
                <dt>{{ row.label }}</dt>
                <dd>{{ row.value || '—' }}</dd>
              </template>
            </dl>
          </template>

          <ElButton class="mt-4 w-full" size="small" @click="emit('select', selectedFlowCode, [])">
            取消选中节点
          </ElButton>
        </template>

        <template v-else>
          <div class="ai-inspector__title mb-3">
            <span class="truncate text-14px font-600">{{ current.summary.name }}</span>
            <ElTag
              size="small"
              effect="plain"
              round
              :type="current.summary.kind === 'alert' ? 'warning' : 'info'"
            >
              {{ KIND_LABELS[current.summary.kind] }}
            </ElTag>
          </div>

          <div class="ai-inspector__section is-first">基本</div>
          <dl class="ai-inspector__list m-0">
            <dt>数据来源</dt>
            <dd>表单「{{ current.summary.form_name }}」</dd>
            <dt>输出数据集</dt>
            <dd>{{ current.summary.dataset_name }}</dd>
            <dt>刷新频率</dt>
            <dd>
              {{ SCHEDULE_LABELS[current.summary.schedule] ?? current.summary.schedule }}
            </dd>
            <dt>计算步骤</dt>
            <dd>{{ current.summary.node_count }} 步</dd>
            <dt>报表版式</dt>
            <dd class="text-[var(--el-text-color-secondary)]">
              {{ current.summary.pattern_code }}
            </dd>
          </dl>

          <!-- 整条算法摊成一句句话，点一行就跳到画布上那个节点 -->
          <template v-if="stepRows.length">
            <div class="ai-inspector__section">怎么算的</div>
            <div class="flex flex-col gap-1">
              <button
                v-for="step in stepRows"
                :key="step.id"
                type="button"
                class="ai-df__step w-full flex cursor-pointer items-center gap-2 rd-4px border-none px-2 py-1.5 text-left text-13px"
                @click="onNodeClick(step.id)"
              >
                <span class="ai-df__step-no shrink-0">{{ step.order }}</span>
                <span class="min-w-0 flex-1 truncate">{{ step.title }}</span>
                <ElTag size="small" effect="plain">{{ step.kind }}</ElTag>
              </button>
            </div>
          </template>

          <div class="ai-inspector__section">
            算出来的列（{{ current.summary.output_columns.length }}）
          </div>
          <div class="flex flex-wrap gap-1">
            <ElTag
              v-for="column in current.summary.output_columns"
              :key="column"
              size="small"
              type="primary"
              effect="plain"
            >
              {{ column }}
            </ElTag>
          </div>

          <template v-if="slotRows.length">
            <div class="ai-inspector__section">用到的字段</div>
            <dl class="ai-inspector__list ai-inspector__list--wide m-0">
              <template v-for="row in slotRows" :key="row.slot">
                <dt>{{ row.label }}</dt>
                <dd>{{ row.code }}</dd>
              </template>
            </dl>
            <p class="m-0 mt-2 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
              对错了字段的话，选中这条报表说「用 XX 字段统计」。
            </p>
          </template>
        </template>
      </div>
    </aside>
  </div>
</template>

<style scoped lang="scss">
.ai-df__stage {
  background: var(--df-bg-color, var(--el-fill-color-light));
}

.ai-df__canvas {
  // 只读：节点点得动但拖不动，连接点和缩放工具条都收起来
  :deep(.node) {
    cursor: pointer;
  }

  :deep(.node__handle),
  :deep(.node__delete-btn) {
    display: none;
  }

  :deep(.canvas__tools) {
    display: none;
  }
}

.ai-inspector {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-left: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-inspector__head {
  border-bottom: 1px solid var(--ai-line);
}

.ai-inspector__title {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
}

.ai-inspector__list {
  display: grid;
  grid-template-columns: 72px minmax(0, 1fr);
  gap: 7px 10px;

  &--wide {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr);
  }

  dt {
    color: var(--el-text-color-secondary);
    overflow-wrap: anywhere;
  }

  dd {
    margin: 0;
    min-width: 0;
    overflow-wrap: anywhere;
    color: var(--el-text-color-primary);
  }
}

/* 和字段、审批节点检视保持同一套层级 */
.ai-inspector__section {
  position: relative;
  margin: 16px 0 8px;
  padding-left: 8px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  &::before {
    position: absolute;
    top: 3px;
    bottom: 3px;
    left: 0;
    width: 2px;
    border-radius: 1px;
    background: var(--el-color-primary);
    content: '';
  }

  &.is-first {
    margin-top: 0;
  }
}

.ai-df__step {
  background: var(--el-fill-color-light);

  &:hover {
    background: var(--el-color-primary-light-9);
  }
}

.ai-df__step-no {
  display: flex;
  width: 16px;
  height: 16px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--el-color-primary-light-8);
  color: var(--el-color-primary);
  font-size: 11px;
}
</style>
