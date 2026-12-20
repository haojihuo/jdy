<script setup lang="ts">
import { computed } from 'vue';
import { ElDrawer } from 'element-plus';
import type { LogRow } from '@/service/api/log-center';
import { FIELD_LABEL } from './log-center-dict';

/** 一条日志的全部字段（只读）。diff / detail / filters 按 JSON 展开。 */
defineOptions({ name: 'LogDetailDrawer' });

const props = defineProps<{ row: LogRow | null }>();
const emit = defineEmits<{ close: [] }>();

const entries = computed(() => {
  if (!props.row) return [];
  return Object.entries(props.row)
    .filter(([, v]) => v !== null && v !== undefined && v !== '')
    .map(([k, v]) => ({ k, label: FIELD_LABEL[k] ?? k, isJson: typeof v === 'object', text: typeof v === 'object' ? JSON.stringify(v, null, 2) : String(v) }));
});
</script>

<template>
  <ElDrawer :model-value="row !== null" title="日志详情" size="520px" @close="emit('close')">
    <div v-for="e in entries" :key="e.k" class="log-detail__row">
      <div class="log-detail__k">{{ e.label }}</div>
      <pre v-if="e.isJson" class="log-detail__json">{{ e.text }}</pre>
      <div v-else class="log-detail__v">{{ e.text }}</div>
    </div>
  </ElDrawer>
</template>

<style scoped>
.log-detail__row {
  display: flex;
  gap: 12px;
  padding: 6px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 13px;
}
.log-detail__k {
  flex: none;
  width: 110px;
  color: var(--el-text-color-secondary);
}
.log-detail__v {
  word-break: break-all;
}
.log-detail__json {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-all;
  font-size: 12px;
}
</style>
