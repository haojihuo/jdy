<template>
  <section class="pg-stat" :class="`pg-stat--${toneName}`" :style="spanStyle">
    <div class="pg-stat__label">{{ label }}</div>
    <div class="pg-stat__value">
      <span class="pg-stat__num">{{ shown }}</span>
      <span v-if="unit" class="pg-stat__unit">{{ unit }}</span>
    </div>
    <div v-if="hint || $slots.default" class="pg-stat__hint"><slot>{{ hint }}</slot></div>
  </section>
</template>

<script setup>
import { computed } from 'vue';

const TONES = ['default', 'primary', 'success', 'warning', 'danger'];

const props = defineProps({
  label: { type: String, default: '' },
  value: { type: [Number, String], default: null },
  unit: { type: String, default: '' },
  hint: { type: String, default: '' },
  // 数字的颜色：default / primary / success / warning / danger
  tone: { type: String, default: 'default' },
  span: { type: [Number, String], default: 1 },
});

const toneName = computed(() => (TONES.includes(props.tone) ? props.tone : 'default'));
const shown = computed(() => {
  if (props.value === null || props.value === undefined || props.value === '') return '—';
  if (typeof props.value === 'number' && Number.isFinite(props.value)) return props.value.toLocaleString('zh-CN', { maximumFractionDigits: 2 });
  return String(props.value);
});
const spanStyle = computed(() => {
  const n = parseInt(props.span, 10) || 1;
  return n > 1 ? { gridColumn: `span ${Math.min(12, n)}` } : null;
});
</script>
