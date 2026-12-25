<script setup lang="ts">
import type { AggregateSchemaView } from '../services/aggregate-api';
import AggregatePageDisplay from './shared/aggregate-page-display.vue';

defineOptions({ name: 'AggregatePageRuntime' });

withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    nodeName?: string;
    /** 系统设置预览传 draft；CUBE 运行态传 published */
    schemaView?: AggregateSchemaView;
  }>(),
  {
    systemAppId: 0,
    columnId: 0,
    nodeName: '',
    schemaView: 'published',
  },
);
</script>

<template>
  <AggregatePageDisplay
    :system-app-id="systemAppId"
    :column-id="columnId"
    :node-name="nodeName"
    :schema-view="schemaView"
  />
</template>
