<script setup lang="ts">
import { ref, watch } from 'vue';
import type { FlowSummary } from '../../types/flow';
import FlowRunLogTable from './FlowRunLogTable.vue';
import FlowScheduleForm from './FlowScheduleForm.vue';

const props = defineProps<{
  open: boolean;
  flow: FlowSummary | null;
  appId: number;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const activeTab = ref<'schedule' | 'logs'>('schedule');
const logTableRef = ref<InstanceType<typeof FlowRunLogTable> | null>(null);

watch(
  () => props.open,
  (v) => {
    if (v) activeTab.value = 'schedule';
  },
);

function close(): void {
  emit('update:open', false);
}

watch(
  () => activeTab.value,
  (t) => {
    if (t === 'logs') logTableRef.value?.refresh();
  },
);

/** 父组件在「更新数据」完成后刷新「更新日志」Tab 列表 */
function refreshRunLogs(): void {
  logTableRef.value?.refresh();
}

defineExpose({ refreshRunLogs });
</script>

<template>
  <ElDrawer
    :model-value="open"
    size="640px"
    destroy-on-close
    append-to-body
    class="fsld"
    @update:model-value="emit('update:open', $event)"
  >
    <template #header>
      <div class="fsld__head">
        <div class="fsld__title">更新规则和日志</div>
        <div class="fsld__sub">数据流：{{ flow?.name ?? '-' }}</div>
      </div>
    </template>
    <div v-if="flow" class="fsld__body">
      <ElTabs v-model="activeTab" class="fsld__tabs">
        <ElTabPane label="更新规则" name="schedule">
          <FlowScheduleForm :flow-id="Number(flow.id)" :app-id="appId" />
        </ElTabPane>
        <ElTabPane label="更新日志" name="logs">
          <FlowRunLogTable ref="logTableRef" :flow-id="Number(flow.id)" :app-id="appId" />
        </ElTabPane>
      </ElTabs>
    </div>
    <template #footer>
      <ElButton @click="close">关闭</ElButton>
    </template>
  </ElDrawer>
</template>

<style scoped>
.fsld__head {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.fsld__title {
  font-size: 16px;
  font-weight: 600;
  color: #0f172a;
}
.fsld__sub {
  font-size: 13px;
  color: #64748b;
}
.fsld__body {
  padding-right: 4px;
}
.fsld__tabs :deep(.el-tabs__header) {
  margin-bottom: 16px;
}
</style>
