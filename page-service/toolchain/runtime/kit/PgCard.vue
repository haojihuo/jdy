<template>
  <section class="pg-card" :class="{ 'pg-card--flush': flush }" :style="spanStyle">
    <header v-if="title || $slots.extra" class="pg-card__head">
      <div class="pg-card__titles">
        <h2 class="pg-card__title">{{ title }}</h2>
        <span v-if="sub" class="pg-card__sub">{{ sub }}</span>
      </div>
      <div v-if="$slots.extra" class="pg-card__extra"><slot name="extra" /></div>
    </header>
    <div class="pg-card__body"><slot /></div>
  </section>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  title: { type: String, default: '' },
  sub: { type: String, default: '' },
  // 在 PgGrid 里占几列
  span: { type: [Number, String], default: 1 },
  // 内容贴边（放表格时用）
  flush: { type: Boolean, default: false },
});

const spanStyle = computed(() => {
  const n = parseInt(props.span, 10) || 1;
  return n > 1 ? { gridColumn: `span ${Math.min(12, n)}` } : null;
});
</script>
