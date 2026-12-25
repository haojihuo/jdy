<script setup lang="ts">
import { ElTag } from 'element-plus';
import type { TagTone } from '@/components/market-govern/govern-dict';

/** 待我处理的一张卡片：标题、一行说明、内容、按钮 */
defineOptions({ name: 'TodoCard' });
defineProps<{ title: string; sub?: string; tags?: { label: string; type?: TagTone }[] }>();
</script>

<template>
  <article class="tdc">
    <h3 class="tdc__title">
      {{ title }}
      <ElTag v-for="t in tags" :key="t.label" size="small" :type="t.type ?? 'info'">{{ t.label }}</ElTag>
    </h3>
    <p v-if="sub" class="tdc__sub">{{ sub }}</p>
    <div class="tdc__body"><slot /></div>
    <div v-if="$slots.actions" class="tdc__act"><slot name="actions" /></div>
  </article>
</template>

<style scoped lang="scss">
.tdc {
  padding: 16px 20px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  background: var(--el-bg-color);

  &__title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin: 0 0 6px;
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    overflow-wrap: anywhere;
  }

  &__sub {
    margin: 0 0 4px;
    font-size: 13px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
  }

  &__body {
    font-size: 13px;
    line-height: 1.7;
    color: var(--el-text-color-regular);
    overflow-wrap: anywhere;

    :deep(p) {
      margin: 0 0 4px;
      white-space: pre-line;
    }
  }

  &__act {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
    font-size: 13px;

    :deep(.el-button + .el-button) {
      margin-left: 0;
    }
  }
}
</style>
