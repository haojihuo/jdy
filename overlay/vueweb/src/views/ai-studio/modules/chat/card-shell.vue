<script setup lang="ts">
/** 对话里所有要用户拿主意的卡共用这一个外壳：标题、正文、底部一排按钮，长得都一样。 */
defineOptions({ name: 'AiStudioChatCard' });

withDefaults(
  defineProps<{
    title: string;
    /** 标题右边的小字 */
    meta?: string;
    tone?: 'normal' | 'danger' | 'warning';
  }>(),
  { meta: '', tone: 'normal' },
);
</script>

<template>
  <section class="chat-card" :class="`is-${tone}`">
    <header class="chat-card__head">
      <span class="chat-card__title">{{ title }}</span>
      <span v-if="meta" class="chat-card__meta">{{ meta }}</span>
    </header>
    <div class="chat-card__body"><slot /></div>
    <footer v-if="$slots.footer" class="chat-card__foot"><slot name="footer" /></footer>
  </section>
</template>

<style scoped lang="scss">
.chat-card {
  --chat-card-line: var(--el-border-color);

  min-width: 0;
  padding: 12px 14px 14px;
  border: 1px solid var(--chat-card-line);
  border-radius: 10px;
  background: var(--el-bg-color);
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-regular);

  &.is-danger {
    --chat-card-line: var(--el-color-danger-light-5);
  }

  &.is-warning {
    --chat-card-line: var(--el-color-warning-light-5);
  }
}

.chat-card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px 10px;
  margin-bottom: 6px;
}

.chat-card__title {
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
  overflow-wrap: anywhere;
}

.chat-card__meta {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.chat-card__body {
  overflow-wrap: anywhere;
}

.chat-card__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 12px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}
</style>
