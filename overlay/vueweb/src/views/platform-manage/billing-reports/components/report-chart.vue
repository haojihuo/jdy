<script setup lang="ts">
import { watch } from 'vue';
import type { ECOption } from '@/hooks/common/echarts';
import { useEcharts } from '@/hooks/common/echarts';

/** 报表用的薄封装：直接用项目已有的 useEcharts（主题、暗色、尺寸自适应都在里面），option 变了整体更新 */
defineOptions({ name: 'BillingReportChart' });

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
