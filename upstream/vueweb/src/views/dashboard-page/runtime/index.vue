<script setup lang="ts">
import { ref } from 'vue';
import type { DashboardSchemaView } from '../types/schema';
import DashboardPageDisplay from './shared/dashboard-page-display.vue';

defineOptions({ name: 'DashboardPageRuntime' });

withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    nodeName?: string;
    schemaView?: DashboardSchemaView;
  }>(),
  {
    systemAppId: 0,
    columnId: 0,
    nodeName: '',
    schemaView: 'published',
  },
);

const displayRef = ref<InstanceType<typeof DashboardPageDisplay> | null>(null);

function enterFullscreen(): void {
  displayRef.value?.enterFullscreen();
}

defineExpose({ enterFullscreen });
</script>

<template>
  <DashboardPageDisplay
    ref="displayRef"
    :system-app-id="systemAppId"
    :column-id="columnId"
    :node-name="nodeName"
    :schema-view="schemaView"
  />
</template>
