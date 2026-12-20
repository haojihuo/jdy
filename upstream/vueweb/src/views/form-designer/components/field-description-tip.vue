<script setup lang="ts">
import { computed } from 'vue';
import { QuestionFilled } from '@element-plus/icons-vue';

defineOptions({ name: 'FieldDescriptionTip' });

const props = defineProps<{
  description?: string;
}>();

const text = computed(() =>
  typeof props.description === 'string' ? props.description.trim() : '',
);
</script>

<template>
  <!-- 触屏没有悬停，同时支持点击弹出 -->
  <ElTooltip
    v-if="text"
    :trigger="['hover', 'click']"
    placement="top"
    :show-after="100"
    popper-class="form-runtime-field-description-tip__popper"
  >
    <template #content>
      <div class="form-runtime-field-description-tip__content">{{ text }}</div>
    </template>
    <span
      class="form-runtime-field-description-tip"
      role="img"
      :aria-label="text"
      @click.stop
      @mousedown.stop
    >
      <ElIcon :size="13"><QuestionFilled /></ElIcon>
    </span>
  </ElTooltip>
</template>

<style scoped lang="scss">
.form-runtime-field-description-tip {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  margin-left: 4px;
  vertical-align: -2px;
  color: var(--el-text-color-placeholder);
  cursor: help;
}

.form-runtime-field-description-tip:hover {
  color: var(--el-color-primary);
}
</style>

<style lang="scss">
.form-runtime-field-description-tip__popper .form-runtime-field-description-tip__content {
  max-width: 280px;
  font-size: 12px;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
