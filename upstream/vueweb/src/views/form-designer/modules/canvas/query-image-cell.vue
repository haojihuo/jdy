<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon, ElImage } from 'element-plus';
import { Picture } from '@element-plus/icons-vue';
import { readSelectDataUploadItems } from '../../utils/select-data-runtime-utils';

defineOptions({ name: 'QueryImageCell' });

const props = withDefaults(
  defineProps<{
    value?: unknown;
    emptyText?: string;
  }>(),
  {
    emptyText: '暂无内容',
  },
);

const items = computed(() => readSelectDataUploadItems(props.value));

const previewUrls = computed(() => items.value.map((item) => item.url).filter(Boolean));

const summary = computed(() => {
  if (items.value.length === 1) return items.value[0]?.name || '图片';
  return `共 ${items.value.length} 张图片`;
});
</script>

<template>
  <span v-if="!items.length" class="query-image-cell__empty">{{ emptyText }}</span>

  <span v-else class="query-image-cell">
    <ElImage
      v-if="previewUrls.length"
      class="query-image-cell__thumb"
      :src="previewUrls[0]"
      :alt="summary"
      fit="cover"
      :preview-src-list="previewUrls"
      preview-teleported
    />
    <span v-else class="query-image-cell__thumb query-image-cell__thumb--blank">
      <ElIcon :size="14"><Picture /></ElIcon>
    </span>

    <span class="query-image-cell__meta">
      <span class="query-image-cell__title" :title="summary">{{ summary }}</span>
      <span v-if="previewUrls.length" class="query-image-cell__hint">点击预览大图</span>
    </span>
  </span>
</template>

<style scoped lang="scss">
.query-image-cell {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  max-width: 100%;
}

.query-image-cell__thumb {
  width: 32px;
  height: 32px;
  flex: none;
  border-radius: 4px;
  overflow: hidden;
  cursor: pointer;
  background: var(--el-fill-color-light);
}

.query-image-cell__thumb--blank {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: default;
  color: var(--el-text-color-placeholder);
}

.query-image-cell__meta {
  display: inline-flex;
  flex-direction: column;
  min-width: 0;
  line-height: 1.3;
}

.query-image-cell__title {
  font-size: 12px;
  color: var(--el-text-color-regular);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.query-image-cell__hint {
  font-size: 11px;
  color: var(--el-color-primary);
}

.query-image-cell__empty {
  color: var(--el-text-color-placeholder);
}
</style>
