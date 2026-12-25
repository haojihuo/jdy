<script setup lang="ts">
import { extName } from '@/utils/ext-name';

/**
 * 「不要在这里发密码、密钥」：会发给 AI 或存下来的地方用，一个弹窗、一块区域只放一句。
 * 是一直看得见的正文，不放进 placeholder；总开关关着时什么都不出。
 */
defineOptions({ name: 'ExtNoSecret' });
</script>

<template>
  <p v-if="extName.enabled" class="no-secret">不要在这里发密码、密钥</p>
</template>

<style scoped lang="scss">
.no-secret {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-muted, var(--el-text-color-regular));
}
</style>
