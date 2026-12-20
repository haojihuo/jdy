<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ArrowDown, ArrowUp, Check, Close, Loading as LoadingIcon } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { CozeEvent, StreamStatus } from '../composables/use-coze-stream';

const props = defineProps<{
  modelValue: boolean;
  status: StreamStatus;
  events: CozeEvent[];
  errorMessage: string;
  finalOutput: Record<string, unknown> | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [val: boolean];
  cancel: [];
  retry: [];
  import: [];
}>();

const visible = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});

const logContainer = ref<HTMLElement | null>(null);
const expandedNodes = ref<Set<number>>(new Set());
const activeTab = ref<'process' | 'result'>('process');

watch(
  () => props.events.length,
  async () => {
    await nextTick();
    if (logContainer.value && activeTab.value === 'process') {
      logContainer.value.scrollTop = logContainer.value.scrollHeight;
    }
  },
);

watch(
  () => props.status,
  (val) => {
    if (val === 'completed') activeTab.value = 'result';
  },
);

function toggleExpand(idx: number): void {
  if (expandedNodes.value.has(idx)) {
    expandedNodes.value.delete(idx);
  } else {
    expandedNodes.value.add(idx);
  }
}

const statusLabel = computed(() => {
  switch (props.status) {
    case 'idle':
      return '准备中';
    case 'running':
      return '执行中...';
    case 'completed':
      return '已完成';
    case 'error':
      return '出错';
    default:
      return '';
  }
});

const statusType = computed(() => {
  switch (props.status) {
    case 'running':
      return 'primary';
    case 'completed':
      return 'success';
    case 'error':
      return 'danger';
    default:
      return 'info';
  }
});

const displayEvents = computed(() =>
  props.events.filter((e) => e.type !== 'ping' && e.type !== 'workflow_start'),
);

const resultSummary = computed(() => {
  if (!props.finalOutput) return null;
  const o = props.finalOutput;
  return {
    success: o.success as boolean,
    message: (o.message as string) || '',
    errors: (o.errors as string[]) || [],
    warnings: (o.warnings as string[]) || [],
    retryCount: (o.retryCount as number) ?? 0,
    parseError: (o.parseError as string) || null,
    hasImportablePtcf: Boolean(o.ptcf || o.lastPtcf || o.templateData),
  };
});

const ptcfJsonText = computed(() => {
  if (!props.finalOutput) return '';
  const o = props.finalOutput;
  const ptcf = o.ptcf ?? o.lastPtcf;
  if (!ptcf) return '';
  if (typeof ptcf === 'string') {
    try {
      return JSON.stringify(JSON.parse(ptcf), null, 2);
    } catch {
      return ptcf;
    }
  }
  try {
    return JSON.stringify(ptcf, null, 2);
  } catch {
    return String(ptcf);
  }
});

const rawOutputText = computed(() => {
  if (!props.finalOutput?.rawOutput) return '';
  return String(props.finalOutput.rawOutput);
});

const fullOutputText = computed(() => {
  if (!props.finalOutput) return '';
  try {
    return JSON.stringify(props.finalOutput, null, 2);
  } catch {
    return '';
  }
});

function formatOutput(output: unknown): string {
  if (!output) return '';
  if (typeof output === 'string') {
    try {
      return JSON.stringify(JSON.parse(output), null, 2);
    } catch {
      return output;
    }
  }
  try {
    return JSON.stringify(output, null, 2);
  } catch {
    return String(output);
  }
}

function onClose(): void {
  visible.value = false;
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="AI 排版执行过程"
    width="800px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
    :close-on-press-escape="status !== 'running'"
    :show-close="status !== 'running'"
  >
    <!-- Status banner -->
    <div class="stream-status-bar" :class="`status-${statusType}`">
      <ElIcon v-if="status === 'running'" class="spin-icon"><LoadingIcon /></ElIcon>
      <ElIcon v-else-if="status === 'completed'"><Check /></ElIcon>
      <ElIcon v-else-if="status === 'error'"><Close /></ElIcon>
      <span>{{ statusLabel }}</span>
      <span v-if="resultSummary" class="status-extra">
        — {{ resultSummary.message }}
        <span v-if="resultSummary.retryCount > 0" class="retry-badge">
          重试 {{ resultSummary.retryCount }} 次
        </span>
      </span>
    </div>

    <!-- Tab switcher -->
    <div class="stream-tabs">
      <button
        class="stream-tab"
        :class="{ active: activeTab === 'process' }"
        @click="activeTab = 'process'"
      >
        执行过程
        <span v-if="displayEvents.length" class="tab-count">({{ displayEvents.length }})</span>
      </button>
      <button
        class="stream-tab"
        :class="{ active: activeTab === 'result' }"
        :disabled="!finalOutput"
        @click="activeTab = 'result'"
      >
        生成结果
      </button>
    </div>

    <!-- Process tab -->
    <div v-show="activeTab === 'process'" ref="logContainer" class="stream-log-area">
      <div v-if="displayEvents.length === 0 && status === 'running'" class="stream-empty">
        正在连接 AI 服务...
      </div>

      <div
        v-for="(evt, idx) in displayEvents"
        :key="idx"
        class="stream-event"
        :class="`event-${evt.type}`"
      >
        <template v-if="evt.type === 'node_start'">
          <div class="event-line">
            <ElIcon class="spin-icon event-icon"><LoadingIcon /></ElIcon>
            <span class="event-text">
              正在执行:
              <strong>{{ evt.node_name }}</strong>
            </span>
          </div>
        </template>

        <template v-else-if="evt.type === 'node_end'">
          <div class="event-line clickable" @click="toggleExpand(idx)">
            <ElIcon class="event-icon success-icon"><Check /></ElIcon>
            <span class="event-text">
              <strong>{{ evt.node_name }}</strong>
              完成
              <span v-if="evt.time_cost_ms" class="time-cost">({{ evt.time_cost_ms }}ms)</span>
            </span>
            <ElIcon class="expand-icon">
              <component :is="expandedNodes.has(idx) ? ArrowUp : ArrowDown" />
            </ElIcon>
          </div>
          <div v-if="expandedNodes.has(idx) && evt.output" class="event-detail">
            <pre>{{ formatOutput(evt.output) }}</pre>
          </div>
        </template>

        <template v-else-if="evt.type === 'workflow_end'">
          <div class="event-line">
            <ElIcon class="event-icon success-icon"><Check /></ElIcon>
            <span class="event-text">
              <strong>生成完成</strong>
              <span v-if="evt.time_cost_ms" class="time-cost">
                总耗时 {{ (evt.time_cost_ms / 1000).toFixed(1) }}s
              </span>
            </span>
          </div>
        </template>

        <template v-else-if="evt.type === 'error'">
          <div class="event-line">
            <ElIcon class="event-icon error-icon"><Close /></ElIcon>
            <span class="event-text error-text">错误: {{ evt.message }}</span>
          </div>
        </template>
      </div>

      <!-- Error message -->
      <div
        v-if="status === 'error' && errorMessage && !displayEvents.some((e) => e.type === 'error')"
        class="error-banner"
      >
        {{ errorMessage }}
      </div>
    </div>

    <!-- Result tab -->
    <div v-show="activeTab === 'result'" class="stream-result-area">
      <template v-if="finalOutput">
        <!-- Success / Error banner -->
        <ElAlert
          v-if="resultSummary?.success"
          title="模板生成成功"
          type="success"
          :closable="false"
          show-icon
          class="result-alert"
        />
        <ElAlert
          v-else-if="resultSummary"
          :title="resultSummary.parseError ? 'JSON 解析失败' : '模板校验失败'"
          type="error"
          :description="resultSummary.parseError || resultSummary.errors.join('\n')"
          :closable="false"
          show-icon
          class="result-alert"
        />

        <!-- Warnings -->
        <div v-if="resultSummary?.warnings?.length" class="result-warnings">
          <p v-for="(w, wi) in resultSummary.warnings" :key="wi" class="warning-line">⚠ {{ w }}</p>
        </div>

        <!-- PTCF JSON -->
        <div v-if="ptcfJsonText" class="result-section">
          <div class="result-section-header">
            <span>模板数据</span>
            <ElTag v-if="resultSummary?.success" type="success" size="small">可导入</ElTag>
            <ElTag v-else type="warning" size="small">仅供参考</ElTag>
          </div>
          <div class="result-code-box">
            <pre>{{ ptcfJsonText }}</pre>
          </div>
        </div>

        <!-- Raw output (when parse failed) -->
        <div v-if="rawOutputText && !ptcfJsonText" class="result-section">
          <div class="result-section-header">
            <span>AI 原始输出</span>
            <ElTag type="danger" size="small">解析失败</ElTag>
          </div>
          <div class="result-code-box raw-output">
            <pre>{{ rawOutputText }}</pre>
          </div>
        </div>

        <!-- Full output (collapsible) -->
        <ElCollapse class="full-output-collapse">
          <ElCollapseItem title="完整输出数据">
            <div class="result-code-box">
              <pre>{{ fullOutputText }}</pre>
            </div>
          </ElCollapseItem>
        </ElCollapse>
      </template>

      <div v-else class="stream-empty">正在生成…</div>
    </div>

    <template #footer>
      <div class="stream-footer">
        <template v-if="status === 'running'">
          <ElButton type="danger" @click="emit('cancel')">取消</ElButton>
        </template>
        <template v-else-if="status === 'completed'">
          <ElButton @click="onClose">关闭</ElButton>
          <ElButton v-if="!resultSummary?.success" @click="emit('retry')">重试</ElButton>
          <ElButton v-if="resultSummary?.success" type="primary" @click="emit('import')">
            导入模板
          </ElButton>
          <ElButton
            v-if="!resultSummary?.success && resultSummary?.hasImportablePtcf"
            type="warning"
            @click="emit('import')"
          >
            强制导入
          </ElButton>
        </template>
        <template v-else-if="status === 'error'">
          <ElButton @click="onClose">关闭</ElButton>
          <ElButton type="primary" @click="emit('retry')">重试</ElButton>
        </template>
        <template v-else>
          <ElButton @click="onClose">关闭</ElButton>
        </template>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.stream-status-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 16px;
  border-radius: 6px;
  font-weight: 600;
  font-size: 14px;
  margin-bottom: 12px;

  &.status-primary {
    background: #ecf5ff;
    color: #409eff;
  }
  &.status-success {
    background: #f0f9eb;
    color: #67c23a;
  }
  &.status-danger {
    background: #fef0f0;
    color: #f56c6c;
  }
  &.status-info {
    background: #f4f4f5;
    color: #909399;
  }
}

.status-extra {
  font-weight: 400;
  font-size: 13px;
}

.retry-badge {
  display: inline-block;
  margin-left: 6px;
  padding: 1px 6px;
  border-radius: 8px;
  background: #fdf6ec;
  color: #e6a23c;
  font-size: 11px;
}

.spin-icon {
  animation: spin 1.2s linear infinite;
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

.stream-tabs {
  display: flex;
  gap: 0;
  border-bottom: 2px solid var(--el-border-color-lighter);
  margin-bottom: 12px;
}

.stream-tab {
  padding: 8px 20px;
  border: none;
  background: none;
  font-size: 14px;
  color: var(--el-text-color-secondary);
  cursor: pointer;
  border-bottom: 2px solid transparent;
  margin-bottom: -2px;
  transition: all 0.2s;

  &:hover:not(:disabled) {
    color: var(--el-color-primary);
  }
  &.active {
    color: var(--el-color-primary);
    border-bottom-color: var(--el-color-primary);
    font-weight: 600;
  }
  &:disabled {
    opacity: 0.4;
    cursor: not-allowed;
  }
}

.tab-count {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.stream-log-area,
.stream-result-area {
  height: 420px;
  overflow-y: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 12px;
  background: #fafbfc;
  font-size: 13px;
}

.stream-empty {
  text-align: center;
  padding: 40px 0;
  color: var(--el-text-color-secondary);
}

.stream-event {
  margin-bottom: 6px;
  &.event-error .event-line {
    color: #f56c6c;
  }
}

.event-line {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 4px 0;

  &.clickable {
    cursor: pointer;
    border-radius: 4px;
    padding: 4px 6px;
    &:hover {
      background: #f0f2f5;
    }
  }
}

.event-icon {
  flex-shrink: 0;
  font-size: 14px;
}
.success-icon {
  color: #67c23a;
}
.error-icon {
  color: #f56c6c;
}
.event-text {
  flex: 1;
}

.time-cost {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-left: 6px;
}

.error-text {
  color: #f56c6c;
}

.expand-icon {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.event-detail {
  margin: 4px 0 8px 22px;
  padding: 8px 12px;
  background: #f5f7fa;
  border-radius: 4px;
  overflow-x: auto;

  pre {
    margin: 0;
    font-size: 11px;
    line-height: 1.5;
    white-space: pre-wrap;
    word-break: break-all;
    max-height: 200px;
    overflow-y: auto;
  }
}

.error-banner {
  margin-top: 12px;
  padding: 10px 14px;
  background: #fef0f0;
  border-radius: 4px;
  color: #f56c6c;
  font-size: 13px;
}

.result-alert {
  margin-bottom: 12px;
}

.result-warnings {
  margin-bottom: 8px;
}

.warning-line {
  margin: 2px 0;
  font-size: 12px;
  color: #e6a23c;
}

.result-section {
  margin-bottom: 12px;
}

.result-section-header {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
  font-weight: 600;
  font-size: 13px;
  color: var(--el-text-color-primary);
}

.result-code-box {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 4px;
  background: #f5f7fa;
  overflow: auto;
  max-height: 260px;

  pre {
    margin: 0;
    padding: 10px 14px;
    font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
    font-size: 12px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-all;
    color: #1e1e1e;
  }

  &.raw-output pre {
    color: #606266;
  }
}

.full-output-collapse {
  margin-top: 8px;

  :deep(.el-collapse-item__header) {
    font-size: 12px;
    color: var(--el-text-color-secondary);
    height: 32px;
  }

  .result-code-box {
    max-height: 180px;

    pre {
      font-size: 11px;
    }
  }
}

.stream-footer {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
</style>
