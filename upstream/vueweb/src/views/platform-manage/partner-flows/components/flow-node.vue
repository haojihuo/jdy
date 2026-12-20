<script setup lang="ts">
import { computed, inject, nextTick, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { WarningFilled } from '@element-plus/icons-vue';
import { Handle, Position, useVueFlow } from '@vue-flow/core';
import { ACTOR_LABEL } from '@/service/api/partner-flow';
import { DESIGNER_KEY, NODE_META, findNode, nodeSummary, portsOf } from './model';

/**
 * 画布上的节点卡片：类型图标、名称、办理方、关键配置摘要、问题红点（P2 §3.2）。
 * 左边一个进线口；右边每个出口一个出线口（审核：通过 / 驳回 / 退回；条件：每个分支 + 默认 …）。
 */
defineOptions({ name: 'PartnerFlowNode' });

const props = defineProps<{ id: string; flowId: string }>();

const ctx = inject(DESIGNER_KEY)!;
const { updateNodeInternals } = useVueFlow(props.flowId);

const node = computed(() => findNode(ctx.graph, props.id));
const meta = computed(() => (node.value ? NODE_META[node.value.type] : null));
const ports = computed(() => (node.value ? portsOf(node.value) : []));
const summary = computed(() => (node.value ? nodeSummary(node.value, { posts: ctx.options.posts }) : []));
const problems = computed(() => ctx.problems.value.get(props.id) ?? []);
const errors = computed(() => problems.value.filter((p) => p.level === 'error'));
const selected = computed(() => ctx.selectedId.value === props.id);
const onPath = computed(() => ctx.pathIds.value.has(props.id));

// 出口增减（加分支、审核超时出口）后让画布重新量出线口位置
watch(
  () => ports.value.map((p) => p.id).join(','),
  async () => {
    await nextTick();
    updateNodeInternals([props.id]);
  },
);
</script>

<template>
  <div
    v-if="node && meta"
    class="pfn"
    :class="[`is-${meta.actor}`, `t-${node.type}`, { 'is-selected': selected, 'has-error': errors.length, 'is-path': onPath }]"
  >
    <Handle v-if="node.type !== 'start'" type="target" :position="Position.Left" class="pfn-handle pfn-handle--in" />
    <header class="pfn-head">
      <span class="pfn-icon"><ElIcon><component :is="meta.icon" /></ElIcon></span>
      <span class="pfn-title">
        <span class="pfn-name">{{ node.name }}</span>
        <span class="pfn-type">{{ meta.label }} · {{ ACTOR_LABEL[meta.actor] }}</span>
      </span>
      <span v-if="problems.length" class="pfn-badge" :class="errors.length ? 'is-bad' : 'is-warn'" :title="problems.map((p) => p.text).join('\n')">
        <ElIcon><WarningFilled /></ElIcon>{{ problems.length }}
      </span>
    </header>
    <p v-for="(line, i) in summary" :key="i" class="pfn-line">{{ line }}</p>
    <ul v-if="ports.length > 1" class="pfn-ports">
      <li v-for="p in ports" :key="p.id" class="pfn-port">
        <span :class="{ 'is-optional': p.optional }">{{ p.label }}</span>
        <Handle :id="p.id" type="source" :position="Position.Right" class="pfn-handle pfn-handle--port" />
      </li>
    </ul>
    <Handle v-else-if="ports.length === 1" :id="ports[0].id" type="source" :position="Position.Right" class="pfn-handle" />
  </div>
</template>

<style scoped>
.pfn {
  position: relative;
  width: 220px;
  padding: 10px 12px;
  font-size: 12px;
  border: 1px solid var(--el-border-color);
  border-left: 4px solid var(--el-color-info);
  border-radius: 10px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 3px rgb(0 0 0 / 6%);
}

.pfn.is-E {
  border-left-color: var(--el-color-primary);
}

.pfn.is-P {
  border-left-color: var(--el-color-warning);
}

.pfn.t-start,
.pfn.t-end_pass {
  border-left-color: var(--el-color-success);
}

.pfn.t-end_reject {
  border-left-color: var(--el-color-danger);
}

.pfn.is-selected {
  border-color: var(--el-color-primary);
  box-shadow: 0 0 0 3px var(--el-color-primary-light-7);
}

.pfn.has-error {
  border-color: var(--el-color-danger-light-5);
}

.pfn.is-path {
  background: var(--el-color-success-light-9);
}

.pfn-head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pfn-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  font-size: 15px;
  border-radius: 7px;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.pfn-title {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.pfn-name {
  overflow: hidden;
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
  text-overflow: ellipsis;
  color: var(--el-text-color-primary);
}

.pfn-type {
  color: var(--el-text-color-secondary);
}

.pfn-badge {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  padding: 0 5px;
  font-size: 11px;
  border-radius: 9px;
}

.pfn-badge.is-bad {
  color: #fff;
  background: var(--el-color-danger);
}

.pfn-badge.is-warn {
  color: #fff;
  background: var(--el-color-warning);
}

.pfn-line {
  margin: 6px 0 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  color: var(--el-text-color-regular);
}

.pfn-ports {
  margin: 8px -12px 0 0;
  padding: 0;
  list-style: none;
  border-top: 1px dashed var(--el-border-color-lighter);
}

.pfn-port {
  position: relative;
  display: flex;
  justify-content: flex-end;
  padding: 3px 14px 3px 0;
  color: var(--el-text-color-regular);
}

.pfn-port .is-optional {
  color: var(--el-text-color-secondary);
}

.pfn-handle {
  width: 10px;
  height: 10px;
  border: 2px solid var(--el-bg-color);
  background: var(--el-color-primary);
}

.pfn-handle--port {
  right: -6px;
}
</style>
