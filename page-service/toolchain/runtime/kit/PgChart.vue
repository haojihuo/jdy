<template>
  <div class="pg-chart" :style="{ height: `${Math.max(120, parseInt(height, 10) || 280)}px` }">
    <div ref="box" class="pg-chart__box" />
    <div v-if="blank" class="pg-chart__empty">{{ empty }}</div>
  </div>
</template>

<script setup>
import * as echarts from 'echarts';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
  // ECharts 的 option。颜色、字体不写就用页面的主题色
  option: { type: Object, default: null },
  height: { type: [Number, String], default: 280 },
  empty: { type: String, default: '没有数据' },
});

const PALETTE = ['#2f6bff', '#22b07d', '#f5a524', '#ef4d4d', '#7a5af8', '#12b5cb', '#f97066', '#8a94a6'];

const box = ref(null);
let chart = null;
let observer = null;

const blank = computed(() => {
  const o = props.option;
  if (!o) return true;
  const series = Array.isArray(o.series) ? o.series : o.series ? [o.series] : [];
  if (series.length === 0) return true;
  if (o.dataset) return false;
  return series.every((s) => !s || !Array.isArray(s.data) || s.data.length === 0);
});

function draw() {
  if (!chart || !props.option) return;
  chart.setOption(
    {
      color: PALETTE,
      textStyle: { fontFamily: 'inherit', color: '#4b5565' },
      grid: { left: 12, right: 16, top: 36, bottom: 12, containLabel: true },
      tooltip: { trigger: 'item', confine: true },
      ...props.option,
    },
    true,
  );
}

onMounted(() => {
  chart = echarts.init(box.value);
  draw();
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(() => chart && chart.resize());
    observer.observe(box.value);
  }
});
watch(() => props.option, draw, { deep: true });
onBeforeUnmount(() => {
  if (observer) observer.disconnect();
  if (chart) chart.dispose();
  chart = null;
});
</script>
