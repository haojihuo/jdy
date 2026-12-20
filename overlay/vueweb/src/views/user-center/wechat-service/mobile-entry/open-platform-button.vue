<script setup lang="ts">
import { TopRight } from '@element-plus/icons-vue';
import { WECHAT_PLATFORM_URL } from '@/components/mobile-entry/h5-entry';

defineOptions({ name: 'OpenPlatformButton' });
</script>

<template>
  <ElButton
    tag="a"
    :href="WECHAT_PLATFORM_URL"
    target="_blank"
    rel="noopener noreferrer"
    data-test="open-platform"
  >
    打开微信公众平台
    <ElIcon class="ml-4px"><TopRight /></ElIcon>
  </ElButton>
</template>
