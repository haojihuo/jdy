<script setup lang="ts">
/** 抽屉里某一页还没有东西：说清「什么时候会有、怎么让它有」，不放一张空盒子插画了事 */
defineOptions({ name: 'AiStudioDockEmpty' });

defineProps<{ title: string; hint?: string }>();
</script>

<template>
  <div class="dock-empty rd-8px px-5 py-6 text-center">
    <div class="text-14px text-[var(--el-text-color-primary)] font-600">{{ title }}</div>
    <p v-if="hint" class="mx-auto mb-0 mt-1.5 max-w-340px text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
      {{ hint }}
    </p>
    <div v-if="$slots.default" class="mt-3"><slot /></div>
  </div>
</template>

<style scoped>
.dock-empty {
  border: 1px dashed var(--el-border-color);
  background: var(--el-fill-color-extra-light);
}
</style>
