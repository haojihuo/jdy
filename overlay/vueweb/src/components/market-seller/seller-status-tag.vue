<script setup lang="ts">
import { computed } from 'vue';
import { ElTag, ElTooltip } from 'element-plus';
import { metaOf } from './seller-dict';
import type { StatusMeta } from './seller-dict';

/**
 * 卖家侧状态标签：传字典（seller-dict 里的 *_STATUS）和值，显示中文名、颜色，悬停说明。
 *   <SellerStatusTag :map="PRODUCT_STATUS" :value="row.status" />
 */
defineOptions({ name: 'SellerStatusTag' });

const props = withDefaults(
  defineProps<{ map: Record<string, StatusMeta>; value?: string | null; size?: 'small' | 'default' | 'large' }>(),
  { value: null, size: 'small' },
);

const meta = computed(() => metaOf(props.map, props.value));
</script>

<template>
  <ElTooltip :disabled="!meta.desc" :content="meta.desc" placement="top">
    <ElTag :type="meta.type" :size="size" effect="light" round>{{ meta.label }}</ElTag>
  </ElTooltip>
</template>
