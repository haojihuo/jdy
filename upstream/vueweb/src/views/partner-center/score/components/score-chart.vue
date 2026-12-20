<script setup lang="ts">
import { watch } from 'vue';
import type { ECOption } from '@/hooks/common/echarts';
import { useEcharts } from '@/hooks/common/echarts';

/** 评分页用的图表薄封装：沿用项目 useEcharts（主题、暗色、自适应），option 变化整体更新 */
defineOptions({ name: 'PartnerScoreChart' });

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
  <div ref="domRef" :style="{ height: height ?? '260px', width: '100%' }" />
</template>
