<script setup lang="ts">
import './style.css';
import FlowListPage from './views/FlowListPage.vue';

defineOptions({ name: 'BasicSettingsDataFactory' });
</script>

<template>
  <div class="df-view-root">
    <FlowListPage />
  </div>
</template>

<style scoped>
.df-view-root {
  width: 100%;
  min-height: 100%;
  box-sizing: border-box;
}
</style>
