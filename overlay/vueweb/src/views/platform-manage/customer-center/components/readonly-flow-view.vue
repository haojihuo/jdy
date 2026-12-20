<script setup lang="ts">
import { computed, provide } from 'vue';
import { ElDescriptions, ElDescriptionsItem, ElTable, ElTableColumn, ElTag } from 'element-plus';
import FlowChain from '@/views/basic-settings/approval-flow-designer/components/flow-chain.vue';
import { createFlowDesigner, flowDesignerKey } from '@/views/basic-settings/approval-flow-designer/use-flow-designer';
import { countFlowNodes, normalizeFlow } from '../definition-normalize';

/**
 * 只读流程图：复用上游审批设计器的 FlowChain（节点卡片 / 条件分支），context.readonly = true
 * → 「+」加节点、删节点、增删分支全部不渲染且方法内也直接 return（use-flow-designer.ts 原有逻辑）；
 * 节点 / 分支改名的笔用 .cc-readonly-flow 样式隐藏并禁用；不挂设置面板、不挂保存 / 启用 / 版本按钮。
 * 点节点只在右侧显示该节点的只读摘要。数据是深拷贝，不回写任何地方。
 */
defineOptions({ name: 'CustomerCenterReadonlyFlowView' });

const props = defineProps<{ payload: unknown; name?: string }>();

const ctx = createFlowDesigner(normalizeFlow(props.payload, props.name ?? ''));
ctx.readonly.value = true;
provide(flowDesignerKey, ctx);

const counts = computed(() => countFlowNodes(ctx.flow.nodes));
const REVOKE: Record<string, string> = { none: '不允许撤回', before_approve: '审批前可撤回', any: '任意时刻可撤回' };
const MODE: Record<string, string> = {
  member: '指定成员',
  role: '指定角色',
  memberField: '表单成员字段',
  initiator: '发起人本人',
  deptLeader: '部门负责人',
};
const STRATEGY: Record<string, string> = { all: '会签（全部同意）', any: '或签（一人同意）', order: '依次审批' };
const VIS: Record<string, string> = { editable: '可编辑', readonly: '只读', hidden: '隐藏' };

const selected = computed(() => ctx.selected.value);
</script>

<template>
  <div class="cc-readonly-flow" data-readonly-viewer="flow">
    <div class="cc-flow-meta">
      <ElTag size="small" type="info">只读</ElTag>
      <span>审核节点 {{ counts.approval }} 个 · 条件分支 {{ counts.condition }} 个</span>
      <span class="cc-muted">撤回规则：{{ REVOKE[ctx.flow.settings.revokeRule] ?? ctx.flow.settings.revokeRule }}</span>
    </div>
    <div class="cc-flow-body">
      <div class="cc-flow-canvas">
        <div class="cc-flow">
          <div class="cc-flow-endpoint cc-flow-endpoint--start">开始</div>
          <FlowChain :chain="ctx.flow.nodes" />
          <div class="cc-flow-endpoint cc-flow-endpoint--end">结束</div>
        </div>
      </div>
      <aside class="cc-flow-side">
        <template v-if="selected?.kind === 'node' && selected.data.type === 'approval'">
          <div class="cc-section-title">{{ selected.data.name }}</div>
          <ElDescriptions :column="1" border size="small">
            <ElDescriptionsItem label="审批人">{{ MODE[selected.data.approver.mode] ?? selected.data.approver.mode }}</ElDescriptionsItem>
            <ElDescriptionsItem v-if="selected.data.approver.members.length" label="成员">
              {{ selected.data.approver.members.map((m) => m.name).join('、') }}
            </ElDescriptionsItem>
            <ElDescriptionsItem v-if="selected.data.approver.roles.length" label="角色">
              {{ selected.data.approver.roles.map((r) => r.name).join('、') }}
            </ElDescriptionsItem>
            <ElDescriptionsItem label="方式">{{ STRATEGY[selected.data.approver.strategy] ?? selected.data.approver.strategy }}</ElDescriptionsItem>
            <ElDescriptionsItem label="按钮">
              {{ selected.data.buttons.filter((b) => b.enabled).map((b) => b.label || b.name).join('、') || '-' }}
            </ElDescriptionsItem>
          </ElDescriptions>
          <div class="cc-section-title">字段权限</div>
          <ElTable :data="selected.data.fields" size="small" border empty-text="全部只读（默认）">
            <ElTableColumn label="字段" prop="label" min-width="100" />
            <ElTableColumn label="权限" width="80">
              <template #default="{ row }">{{ VIS[row.visibility] ?? row.visibility }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
        <template v-else-if="selected?.kind === 'branch'">
          <div class="cc-section-title">{{ selected.data.name }}</div>
          <div v-if="selected.data.isDefault" class="cc-muted">默认分支（其他条件都不满足时）</div>
          <ElTable v-else :data="selected.data.condition.rules" size="small" border empty-text="无条件">
            <ElTableColumn label="字段" prop="fieldLabel" min-width="90" />
            <ElTableColumn label="运算" prop="operator" width="80" />
            <ElTableColumn label="值" min-width="90">
              <template #default="{ row }">{{ Array.isArray(row.value) ? row.value.join('、') : row.value ?? '-' }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
        <div v-else class="cc-muted">点击节点或分支查看配置（只读）</div>
      </aside>
    </div>
  </div>
</template>

<style scoped lang="scss">
.cc-flow-meta {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 10px;
  font-size: 13px;
}

.cc-flow-body {
  display: flex;
  gap: 12px;
  min-height: 420px;
}

.cc-flow-canvas {
  flex: 1;
  min-width: 0;
  overflow: auto;
  padding: 24px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.cc-flow {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: max-content;
  margin: 0 auto;
}

.cc-flow-endpoint {
  width: 160px;
  padding: 10px 0;
  border-radius: 8px;
  font-size: 14px;
  font-weight: 600;
  text-align: center;
  color: #fff;
}

.cc-flow-endpoint--start {
  background: linear-gradient(90deg, #5cbf7a, #3fae63);
}

.cc-flow-endpoint--end {
  background: linear-gradient(90deg, #ff8f9c, #ff6b7d);
}

.cc-flow-side {
  width: 300px;
  flex-shrink: 0;
}
</style>
