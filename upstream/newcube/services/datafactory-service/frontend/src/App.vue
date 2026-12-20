<script setup lang="ts">
</script>

<template>
  <div class="df-app-shell">
    <router-view :key="$route.fullPath" />
  </div>
</template>

<style scoped>
.df-app-shell {
  min-height: 100vh;
  background: var(--bg-color);
}
</style>
