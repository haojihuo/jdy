<script setup lang="ts">
import { computed, provide, reactive, watch } from 'vue';
import { ElEmpty, ElTag } from 'element-plus';
import type { AiApprovalFlowSummary, AiField } from '@/service/api/ai-generator';
import FlowChain from '@/views/basic-settings/approval-flow-designer/components/flow-chain.vue';
import {
  createFlowDesigner,
  flowDesignerKey,
} from '@/views/basic-settings/approval-flow-designer/use-flow-designer';
import {
  createFlowSettings,
  normalizeFlowSettings,
} from '@/views/basic-settings/approval-flow-designer/types';
import type {
  ConditionBranch,
  FlowModel,
  FlowNode,
} from '@/views/basic-settings/approval-flow-designer/types';
import { normalizeFlowNodes } from '@/views/basic-settings/approval-flow-designer/utils/normalize-flow';
import FlowInspector from './flow-inspector.vue';

defineOptions({ name: 'AiStudioFlowCanvas' });

const props = defineProps<{
  flow: AiApprovalFlowSummary | null;
  fields: AiField[];
  formName: string;
  selectedIds: string[];
}>();

const emit = defineEmits<{
  (e: 'select', kind: 'flow_node' | 'flow_branch', ids: string[]): void;
}>();

/**
 * 复用审批流设计器的画布，锁成只读。
 *
 * 蓝图里的 flow 就是设计器保存的那份结构（ApprovalFlowBuilder 按它的类型造的），
 * 所以画出来和发布后在「流程设计」里看到的一模一样。设计器的右侧配置面板不复用：
 * 它要按 systemAppId/columnId 去拉字段，而这套系统还没发布，栏目都不存在。
 */
const ctx = createFlowDesigner(
  reactive({
    version: 1,
    systemAppId: null,
    columnId: null,
    columnName: props.formName,
    nodes: [],
    settings: createFlowSettings(),
  }) as FlowModel,
);
ctx.readonly.value = true;
provide(flowDesignerKey, ctx);

const revokeRule = computed(() => props.flow?.revoke_rule ?? '');

/** 递归找到某个 id 对应的节点或分支，用来把外部选区同步回画布 */
function locate(
  nodes: FlowNode[],
  id: string,
): { kind: 'node'; data: FlowNode } | { kind: 'branch'; data: ConditionBranch } | null {
  for (const node of nodes) {
    if (node.id === id) return { kind: 'node', data: node };
    if (node.type === 'condition') {
      for (const branch of node.branches) {
        if (branch.id === id) return { kind: 'branch', data: branch };
        const hit = locate(branch.children, id);
        if (hit) return hit;
      }
    }
  }
  return null;
}

interface NodeExtras {
  name?: string;
  fields?: Array<{ visibility?: string }>;
  buttons?: Array<{ key?: string; enabled?: boolean }>;
}

function noteOf(node: FlowNode, out: Array<{ id: string; text: string }>) {
  const extras = node as unknown as NodeExtras;
  const fields = Array.isArray(extras.fields) ? extras.fields : [];
  const editable = fields.filter((f) => f.visibility === 'editable').length;
  const hidden = fields.filter((f) => f.visibility === 'hidden').length;
  const rollback = (extras.buttons ?? []).some((b) => b.key === 'rollback' && b.enabled);
  const parts = [
    editable ? `能填 ${editable} 项` : '',
    hidden ? `看不到 ${hidden} 项` : '',
    rollback ? '可以退回重做' : '',
  ].filter(Boolean);
  if (parts.length) out.push({ id: node.id, text: `「${extras.name || '审批'}」${parts.join('，')}` });
}

/**
 * 每一步审批的「能填哪几项、看不到哪几项、能不能退回」：AI 改的多半就是这些，
 * 画布节点上看不出来，在画布上方逐步列一行，点节点再看具体是哪几项。
 */
function stepNotes(nodes: FlowNode[], out: Array<{ id: string; text: string }> = []) {
  for (const node of nodes) {
    if (node.type === 'condition') {
      for (const branch of node.branches) stepNotes(branch.children, out);
    } else {
      noteOf(node, out);
    }
  }
  return out;
}

const notes = computed(() => stepNotes(ctx.flow.nodes));

/** 正在由外部选区驱动画布，画布的 selected 变化别再反过来 emit */
let syncingFromProps = false;

function applySelectionFromProps(): void {
  syncingFromProps = true;
  try {
    const id = props.selectedIds[0];
    const hit = id ? locate(ctx.flow.nodes, id) : null;
    if (!hit) ctx.clearSelection();
    else if (hit.kind === 'node') ctx.selectNode(hit.data);
    else ctx.selectBranch(hit.data);
  } finally {
    syncingFromProps = false;
  }
}

/** 蓝图换了一版就整份重画。深拷贝：归一化会原地补默认值，不能改到视图数据上 */
watch(
  () => props.flow,
  (flow) => {
    const nodes = JSON.parse(JSON.stringify(flow?.flow?.nodes ?? [])) as FlowNode[];
    normalizeFlowNodes(nodes);
    ctx.flow.nodes.splice(0, ctx.flow.nodes.length, ...nodes);
    Object.assign(ctx.flow.settings, normalizeFlowSettings(flow?.flow?.settings));
    applySelectionFromProps();
  },
  { immediate: true },
);

watch(
  () => props.selectedIds,
  (ids) => {
    const current = ctx.selected.value?.data.id ?? '';
    if ((ids[0] ?? '') === current) return;
    applySelectionFromProps();
  },
);

// 同步刷新：applySelectionFromProps 里的标记位要能盖住这次回调
watch(
  ctx.selected,
  (target) => {
    if (syncingFromProps) return;
    if (!target) {
      if (props.selectedIds.length) emit('select', 'flow_node', []);
      return;
    }
    emit('select', target.kind === 'node' ? 'flow_node' : 'flow_branch', [target.data.id]);
  },
  { flush: 'sync' },
);

const REVOKE_LABELS: Record<string, string> = {
  any: '随时可撤回',
  none: '不可撤回',
  before_approve: '首个节点审批前可撤回',
};
</script>

<template>
  <div class="ai-flow h-full min-h-0 flex overflow-hidden">
    <div class="min-w-0 flex flex-col flex-1 overflow-hidden">
      <ElEmpty v-if="!flow" class="m-auto" description="这张表单没有审批流" :image-size="70" />

      <template v-else>
        <div
          class="flex shrink-0 flex-wrap items-center gap-2 px-3 pt-3 text-12px text-[var(--el-text-color-secondary)]"
        >
          <span>
            这是发布后「流程设计」里的样子。点节点或分支头查看配置，左侧对话里说要怎么改。
          </span>
          <ElTag size="small" effect="plain">
            撤回规则：{{ REVOKE_LABELS[revokeRule] ?? '首个节点审批前可撤回' }}
          </ElTag>
        </div>

        <div v-if="notes.length" class="flex shrink-0 flex-wrap gap-1.5 px-3 pt-2">
          <ElTag
            v-for="note in notes"
            :key="note.id"
            size="small"
            effect="light"
            type="success"
            class="cursor-pointer"
            @click="emit('select', 'flow_node', [note.id])"
          >
            {{ note.text }}
          </ElTag>
        </div>

        <div class="ai-flow__canvas min-h-0 flex-1 overflow-auto">
          <div class="ai-flow__graph">
            <div class="ai-flow__endpoint ai-flow__endpoint--start">
              <span class="ai-flow__endpoint-title">开始</span>
              <span class="ai-flow__endpoint-sub">审批流开始</span>
            </div>

            <FlowChain :chain="ctx.flow.nodes" />

            <div class="ai-flow__endpoint ai-flow__endpoint--end">结束</div>
          </div>
        </div>
      </template>
    </div>

    <FlowInspector
      class="w-300px shrink-0 border-l border-[var(--el-border-color-lighter)] border-solid"
      :target="ctx.selected.value"
      :fields="fields"
      :revoke-rule="revokeRule"
    />
  </div>
</template>

<style scoped lang="scss">
.ai-flow__canvas {
  padding: 24px 24px 60px;

  // 节点名在设计器里能双击改名，工作台只读：名字点下去等于点卡片
  :deep(.editable-text) {
    pointer-events: none;
  }

  :deep(.editable-text__pen) {
    display: none;
  }
}

.ai-flow__graph {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: max-content;
  margin: 0 auto;
}

.ai-flow__endpoint {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 160px;
  padding: 10px 0;
  border-radius: 8px;
  font-size: 14px;
  font-weight: 600;
  color: #fff;
}

.ai-flow__endpoint--start {
  background: linear-gradient(90deg, #5cbf7a, #3fae63);
}

.ai-flow__endpoint--end {
  background: linear-gradient(90deg, #ff8f9c, #ff6b7d);
}

.ai-flow__endpoint-title {
  font-size: 14px;
}

.ai-flow__endpoint-sub {
  font-size: 12px;
  font-weight: 400;
  opacity: 0.9;
}
</style>
