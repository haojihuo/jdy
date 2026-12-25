<script setup lang="ts">
import { TopRight } from '@element-plus/icons-vue';
import { WECHAT_DEVELOPER_URL, WECHAT_PLATFORM_URL } from '@/components/mobile-entry/h5-entry';

/** 微信把设置分在两个网站：developer = 微信开发者平台，mp = 微信公众平台 */
defineOptions({ name: 'OpenPlatformButton' });

defineProps<{ site: 'developer' | 'mp' }>();
</script>

<template>
  <ElButton
    tag="a"
    :href="site === 'developer' ? WECHAT_DEVELOPER_URL : WECHAT_PLATFORM_URL"
    target="_blank"
    rel="noopener noreferrer"
    :data-test="`open-${site}`"
  >
    {{ site === 'developer' ? '打开微信开发者平台' : '打开微信公众平台' }}
    <ElIcon class="ml-4px"><TopRight /></ElIcon>
  </ElButton>
</template>
