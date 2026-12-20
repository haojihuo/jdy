<script setup lang="ts">
import { ElTag, ElTooltip } from 'element-plus';
import type { Meta } from './market-dict';

/** 状态标签：颜色取字典 tone，有说明时悬停显示（如「待平台审核」「待开通」） */
defineOptions({ name: 'MarketStatusTag' });

defineProps<{ meta: Meta; size?: 'small' | 'default' | 'large' }>();
</script>

<template>
  <ElTooltip v-if="meta.desc" :content="meta.desc" placement="top">
    <ElTag :type="meta.tone" :size="size ?? 'small'" effect="light" disable-transitions class="cursor-help">{{ meta.label }}</ElTag>
  </ElTooltip>
  <ElTag v-else :type="meta.tone" :size="size ?? 'small'" effect="light" disable-transitions>{{ meta.label }}</ElTag>
</template>
