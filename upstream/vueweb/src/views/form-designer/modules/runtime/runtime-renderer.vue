<script setup lang="ts">
import { defineAsyncComponent } from 'vue';
import RuntimeField from './runtime-field.vue';
import type { RuntimeNode } from './types/runtime-node';
import type { FormRuntimeMode } from './types';

defineOptions({ name: 'RuntimeRenderer' });

const WidgetRenderer = defineAsyncComponent(() => import('./widgets/widget-renderer.vue'));
const RuntimeContainer = defineAsyncComponent(() => import('./runtime-container.vue'));

defineProps<{
  node: RuntimeNode;
  mode: FormRuntimeMode;
}>();

const model = defineModel<unknown>();
</script>

<template>
  <RuntimeField v-if="node.type === 'field'" v-model="model" :field="node.field" :mode="mode" />
  <WidgetRenderer v-else-if="node.type === 'widget'" :node="node" :mode="mode" />
  <RuntimeContainer
    v-else-if="node.type === 'tabs' || node.type === 'subform'"
    :node="node"
    :mode="mode"
  />
  <span
    v-else
    class="form-runtime-renderer--placeholder"
    :data-runtime-node-type="node.type"
    aria-hidden="true"
  />
</template>

<style scoped lang="scss">
.form-runtime-renderer--placeholder {
  display: block;
  min-height: 0;
}
</style>
