<script setup lang="ts">
import { defineAsyncComponent } from 'vue';
import '../data-factory/style.css';

const FlowDesignerPage = defineAsyncComponent(
  () => import('../data-factory/views/FlowDesignerPage.vue'),
);

defineOptions({ name: 'BasicSettingsDataFactoryDesigner' });
</script>

<template>
  <div class="df-designer-root">
    <FlowDesignerPage />
  </div>
</template>

<style scoped>
.df-designer-root {
  width: 100%;
  height: 100vh;
  min-height: 100vh;
  overflow: hidden;
  box-sizing: border-box;
}
</style>
