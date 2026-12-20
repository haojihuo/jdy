<script setup lang="ts">
/** 页面容器（ai-locked）：标题 + 右侧操作区 + 内容卡片；自动把标题同步给父页。 */
import { watchEffect } from 'vue';
import { bridge } from '../bridge';

const props = defineProps<{ title: string; description?: string; plain?: boolean }>();

watchEffect(() => {
  if (props.title) bridge.title(props.title);
});
</script>

<template>
  <div class="hs-page">
    <div class="hs-page__header">
      <div>
        <h2 class="hs-page__title">{{ title }}</h2>
        <p v-if="description" class="hs-page__desc">{{ description }}</p>
      </div>
      <div class="hs-page__actions"><slot name="actions" /></div>
    </div>
    <div v-if="plain" class="hs-page__body"><slot /></div>
    <el-card v-else shadow="never" class="hs-page__body"><slot /></el-card>
  </div>
</template>

<style scoped>
.hs-page { padding: 16px 20px; min-height: 100%; box-sizing: border-box; }
.hs-page__header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 14px; }
.hs-page__title { margin: 0; font-size: 18px; font-weight: 600; color: var(--el-text-color-primary); line-height: 28px; }
.hs-page__desc { margin: 4px 0 0; color: var(--el-text-color-secondary); font-size: 13px; }
.hs-page__actions { display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }
</style>
