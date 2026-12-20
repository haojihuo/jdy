<script setup lang="ts">
import { computed, inject, nextTick, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { Check, Close, WarningFilled } from '@element-plus/icons-vue';
import { type Connection, Handle, Position, useVueFlow } from '@vue-flow/core';
import { WF_EDITOR_KEY } from './context';
import { ELSE_PORT, WF_NODE_METAS, findNode, nodeSummary, nodeTitle } from './model';

/**
 * 画布上的一个节点卡片：图标 + 名称 + 一行摘要；左边一个进线口，右边一个出线口。
 * 条件判断的每个分支各有一个出线口（最后是「否则」）。卡片右上角显示问题数，或上一次测试里这一步的结果。
 */

defineOptions({ name: 'WfNode' });

const props = defineProps<{ id: string }>();

const editor = inject(WF_EDITOR_KEY);
const { updateNodeInternals } = useVueFlow();

const node = computed(() => (editor ? findNode(editor.ctx.value.wf, props.id) : undefined));
const meta = computed(() => WF_NODE_METAS[node.value?.type ?? 'llm']);
const summary = computed(() => (editor && node.value ? nodeSummary(editor.ctx.value, node.value) : []));
const problems = computed(() => editor?.problems.value.get(props.id) ?? []);
const step = computed(() => editor?.steps.value.get(props.id));
const selected = computed(() => editor?.selectedId.value === props.id);
const branches = computed(() => node.value?.branches ?? []);
/** 拉线时的校验（成环、连回开始、重复的线都不让连） */
const canConnect = (c: Connection) => editor?.canConnect(c) ?? true;

// 分支增减后出线口的位置变了，要让画布重新量一遍，线才接得准
watch(
  () => branches.value.map((b) => b.id).join(','),
  async () => {
    await nextTick();
    updateNodeInternals([props.id]);
  },
);

const runBadge = computed<{ text: string; cls: string } | null>(() => {
  const s = step.value;
  if (!s) return null;
  if (s.status === 'succeeded') return { text: s.duration_ms >= 100 ? `${(s.duration_ms / 1000).toFixed(1)} 秒` : '完成', cls: 'is-ok' };
  if (s.status === 'failed') return { text: '失败', cls: 'is-failed' };
  if (s.status === 'running') return { text: '处理中', cls: 'is-running' };
  return { text: '没走到', cls: 'is-skipped' };
});

/** 上一次测试里条件判断走了哪个出口 */
const chosen = computed(() => (step.value?.status === 'succeeded' ? step.value.outputs?.branch : undefined));
</script>

<template>
  <div v-if="node" class="wfn" :class="[`is-${node.type}`, { 'is-selected': selected, 'has-problem': problems.length > 0, 'is-skipped': step?.status === 'skipped' }]">
    <Handle v-if="node.type !== 'start'" type="target" :position="Position.Left" :is-valid-connection="canConnect" class="wfn-handle" />

    <header class="wfn-head">
      <span class="wfn-icon" aria-hidden="true">
        <ElIcon><component :is="meta.icon" /></ElIcon>
      </span>
      <span class="wfn-title">
        <span class="wfn-name">{{ nodeTitle(node) }}</span>
        <span class="wfn-type">{{ meta.label }}</span>
      </span>
      <span v-if="problems.length" class="wfn-badge is-bad" :title="problems.map((p) => p.text).join('\n')">
        <ElIcon><WarningFilled /></ElIcon>
        {{ problems.length }}
      </span>
      <span v-else-if="runBadge" class="wfn-badge" :class="runBadge.cls">
        <ElIcon v-if="runBadge.cls === 'is-ok'"><Check /></ElIcon>
        <ElIcon v-else-if="runBadge.cls === 'is-failed'"><Close /></ElIcon>
        {{ runBadge.text }}
      </span>
    </header>

    <p v-for="(line, i) in summary" :key="i" class="wfn-line">{{ line }}</p>

    <ul v-if="node.type === 'condition'" class="wfn-ports">
      <li v-for="b in branches" :key="b.id" class="wfn-port" :class="{ 'is-hit': chosen === b.id }">
        <span>{{ b.name || '分支' }}</span>
        <Handle :id="b.id" type="source" :position="Position.Right" :is-valid-connection="canConnect" class="wfn-handle wfn-handle--port" />
      </li>
      <li class="wfn-port is-else" :class="{ 'is-hit': chosen === ELSE_PORT }">
        <span>否则</span>
        <Handle :id="ELSE_PORT" type="source" :position="Position.Right" :is-valid-connection="canConnect" class="wfn-handle wfn-handle--port" />
      </li>
    </ul>

    <Handle v-if="node.type !== 'end' && node.type !== 'condition'" type="source" :position="Position.Right" :is-valid-connection="canConnect" class="wfn-handle" />
  </div>
</template>

<style scoped lang="scss">
.wfn {
  position: relative;
  width: 232px;
  padding: 12px 14px;
  background: var(--at-surface);
  border: 1px solid #d5dbe5;
  border-radius: 12px;
  box-shadow: var(--at-shadow);
  transition:
    border-color 0.15s,
    box-shadow 0.15s;

  &:hover {
    border-color: #b9c2cf;
  }

  &.has-problem {
    border-color: #e7b0a8;
  }

  &.is-selected {
    border-color: var(--at-blue);
    box-shadow: 0 0 0 3px var(--el-color-primary-light-8);
  }

  &.is-skipped {
    opacity: 0.62;
  }
}

.wfn-head {
  display: flex;
  gap: 10px;
  align-items: center;
}

.wfn-icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  font-size: 17px;
  color: var(--at-text);
  background: var(--at-fill);
  border-radius: 8px;

  .is-llm &,
  .is-ocr &,
  .is-knowledge & {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
  }

  .is-condition &,
  .is-transform & {
    color: var(--at-amber);
    background: var(--at-amber-soft);
  }
}

.wfn-title {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.wfn-name {
  overflow: hidden;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wfn-type {
  font-size: 12px;
  line-height: 1.4;
  color: var(--at-faint);
}

.wfn-badge {
  display: inline-flex;
  flex: 0 0 auto;
  gap: 3px;
  align-items: center;
  align-self: flex-start;
  height: 20px;
  padding: 0 6px;
  font-size: 12px;
  color: var(--at-muted);
  white-space: nowrap;
  background: var(--at-fill);
  border-radius: 10px;

  &.is-bad {
    color: var(--at-red);
    background: var(--el-color-danger-light-9);
  }

  &.is-ok {
    color: var(--at-green);
    background: var(--at-green-soft);
  }

  &.is-failed {
    color: #fff;
    background: var(--at-red);
  }

  &.is-running {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
  }
}

.wfn-line {
  display: -webkit-box;
  margin: 8px 0 0;
  overflow: hidden;
  -webkit-line-clamp: 2;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-muted);
  -webkit-box-orient: vertical;
}

.wfn-ports {
  padding: 0;
  margin: 10px 0 0;
  list-style: none;
}

.wfn-port {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  height: 28px;
  padding: 0 10px;
  font-size: 12px;
  color: var(--at-text);
  background: var(--at-fill);
  border-radius: 6px;

  & + & {
    margin-top: 4px;
  }

  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &.is-else {
    color: var(--at-muted);
  }

  &.is-hit {
    font-weight: 500;
    color: var(--at-green);
    background: var(--at-green-soft);
  }
}

/* 连线口：做大一点好拉线；条件分支的出口贴在各自那一行的右边 */
.wfn-handle {
  width: 12px;
  height: 12px;
  background: var(--at-surface);
  border: 2px solid #9aa5b5;
  transition:
    border-color 0.15s,
    background-color 0.15s;

  &:hover,
  &.connecting,
  &.valid {
    background: var(--at-blue);
    border-color: var(--at-blue);
  }

  /* 进出线口固定在标题那一行的高度（不跟着卡片高矮变），同一排的节点连线才是平的 */
  &.vue-flow__handle-left {
    top: 28px;
    left: -7px;
  }

  &.vue-flow__handle-right {
    top: 28px;
    right: -7px;
  }

  &--port.vue-flow__handle-right {
    top: 50%;
    right: -21px;
  }

  /* 看不见的一圈，扩大能拉线的范围 */
  &::after {
    position: absolute;
    inset: -8px;
    content: '';
    border-radius: 50%;
  }
}
</style>
