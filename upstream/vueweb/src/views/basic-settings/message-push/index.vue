<script setup lang="ts">
import MessageServicePushSetting from '@/views/message-service/push-setting/index.vue';

defineOptions({ name: 'BasicSettingsMessagePush' });
</script>

<template>
  <div class="h-full min-h-0 flex flex-col sm:flex-1-hidden">
    <MessageServicePushSetting />
  </div>
</template>
