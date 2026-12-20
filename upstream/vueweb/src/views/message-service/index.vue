<script setup lang="ts">
defineOptions({ name: 'MessageService' });
</script>

<template>
  <div class="message-service">
    <RouterView />
  </div>
</template>

<style scoped lang="scss">
.message-service {
  height: 100%;
  min-height: 0;
}
</style>
