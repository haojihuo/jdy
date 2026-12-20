<template>
  <div class="pg-grid" :style="style"><slot /></div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  // 分几列；窄了自己会少排几列（每列不窄于 min）
  cols: { type: [Number, String], default: 3 },
  gap: { type: [Number, String], default: 16 },
  min: { type: [Number, String], default: 220 },
});

const style = computed(() => {
  const cols = Math.min(12, Math.max(1, parseInt(props.cols, 10) || 1));
  const gap = Math.max(0, parseInt(props.gap, 10) || 0);
  const min = Math.max(80, parseInt(props.min, 10) || 220);
  return {
    gap: `${gap}px`,
    gridTemplateColumns: `repeat(auto-fit, minmax(max(${min}px, calc((100% - ${(cols - 1) * gap}px) / ${cols})), 1fr))`,
  };
});
</script>
