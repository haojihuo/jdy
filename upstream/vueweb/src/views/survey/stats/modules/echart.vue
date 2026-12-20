<script setup lang="ts">
import { watch } from 'vue';
import type { ECOption } from '@/hooks/common/echarts';
import { useEcharts } from '@/hooks/common/echarts';

/** 薄封装：option 变了就整体更新 */
const props = defineProps<{ option: ECOption; height?: string }>();

const { domRef, updateOptions } = useEcharts(() => props.option, {
  onRender() {},
  onUpdated() {},
});

watch(
  () => props.option,
  () => {
    void updateOptions(() => props.option);
  },
  { deep: true },
);
</script>

<template>
  <div ref="domRef" :style="{ height: height ?? '220px', width: '100%' }" />
</template>
