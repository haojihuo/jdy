<script setup lang="ts">
import PushMessagePage from './push-message/page.vue';

defineOptions({ name: 'MessageServicePushSetting' });
</script>

<template>
  <div class="message-push-layout h-full min-h-0 flex flex-col sm:flex-1-hidden">
    <div
      class="message-push-layout__panel min-h-0 flex flex-col flex-1 overflow-hidden card-wrapper"
    >
      <main class="message-push-layout__content min-h-0 flex flex-col flex-1 overflow-hidden">
        <PushMessagePage />
      </main>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use './styles.scss';
</style>
