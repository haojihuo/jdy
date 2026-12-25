<script setup lang="ts">
import type { RuntimeNode } from '../types/runtime-node';
import type { FormRuntimeMode } from '../types';
import QueryControl from '../controls/query-control.vue';

defineOptions({ name: 'WidgetRenderer' });

defineProps<{
  node: RuntimeNode;

  mode: FormRuntimeMode;
}>();
</script>

<template>
  <QueryControl
    v-if="node.widgetType === 'query'"
    class="form-runtime-query-widget"
    :field="node.field"
    :mode="mode"
  />

  <span
    v-else
    class="form-runtime-widget-renderer--placeholder"
    :data-widget-type="node.widgetType ?? 'unknown'"
    aria-hidden="true"
  />
</template>

<style scoped lang="scss">
.form-runtime-query-widget {
  width: 100%;

  min-width: 0;
}

.form-runtime-widget-renderer--placeholder {
  display: block;

  min-height: 0;
}
</style>
