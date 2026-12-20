<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import type { DashboardSchemaView } from './types/schema';
import { readDashboardRouteContext } from './utils/route-context';
import DashboardPageDisplay from './runtime/shared/dashboard-page-display.vue';

/**
 * 仪表盘模块壳。预览/展示内容统一复用 runtime/shared/dashboard-page-display.vue。
 */
defineOptions({ name: 'DashboardPage' });

const route = useRoute();
const ctx = computed(() => readDashboardRouteContext(route.query));

const schemaView = computed<DashboardSchemaView>(() => {
  const raw = route.query.schemaView;
  const text = Array.isArray(raw) ? raw[0] : raw;
  return text === 'draft' ? 'draft' : 'published';
});
</script>

<template>
  <DashboardPageDisplay
    :system-app-id="ctx.systemAppId"
    :column-id="ctx.columnId"
    :node-name="ctx.nodeName"
    :schema-view="schemaView"
  />
</template>
