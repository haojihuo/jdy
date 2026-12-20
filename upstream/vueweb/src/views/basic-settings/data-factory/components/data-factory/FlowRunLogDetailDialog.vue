<script setup lang="ts">
import { formatRunDateTime } from '../../utils/formatRunDateTime';
import { formatRunTriggerSource } from '../../utils/flowRunTriggerDisplay';
import FlowRunStatusTag from './FlowRunStatusTag.vue';

defineProps<{
  open: boolean;
  payload: { run: Record<string, unknown>; lines: unknown[] } | null;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

function close(): void {
  emit('update:open', false);
}
</script>

<template>
  <ElDialog
    :model-value="open"
    title="运行详情"
    width="720px"
    destroy-on-close
    append-to-body
    class="frldd"
    @update:model-value="emit('update:open', $event)"
  >
    <template v-if="payload?.run">
      <ElDescriptions :column="1" border size="small">
        <ElDescriptionsItem label="状态">
          <FlowRunStatusTag :status="payload.run.status" />
        </ElDescriptionsItem>
        <ElDescriptionsItem label="触发">
          {{ formatRunTriggerSource(payload.run.trigger_source) }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="开始">
          {{ formatRunDateTime(payload.run.start_time) }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="结束">
          {{ formatRunDateTime(payload.run.end_time) }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="耗时(ms)">
          {{ payload.run.duration_ms ?? '-' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="输入行">
          {{ payload.run.input_row_count ?? '-' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="输出行">
          {{ payload.run.output_row_count ?? '-' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="输出表">
          {{ payload.run.output_table_name ?? '-' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="错误">{{ payload.run.error_message ?? '-' }}</ElDescriptionsItem>
      </ElDescriptions>
      <div v-if="payload.run.sql_snapshot" class="frldd__block">
        <div class="frldd__label">SQL 快照</div>
        <pre class="frldd__pre">{{ payload.run.sql_snapshot }}</pre>
      </div>
      <div v-if="payload.run.error_stack" class="frldd__block">
        <div class="frldd__label">异常堆栈</div>
        <pre class="frldd__pre">{{ payload.run.error_stack }}</pre>
      </div>
    </template>
    <template #footer>
      <ElButton @click="close">关闭</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.frldd__block {
  margin-top: 14px;
}
.frldd__label {
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  margin-bottom: 6px;
}
.frldd__pre {
  margin: 0;
  padding: 10px 12px;
  background: #0f172a;
  color: #e2e8f0;
  border-radius: 8px;
  font-size: 12px;
  line-height: 1.45;
  max-height: 220px;
  overflow: auto;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
