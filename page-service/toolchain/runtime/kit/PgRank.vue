<template>
  <div class="pg-rank">
    <div v-for="(item, index) in list" :key="index" class="pg-rank__row">
      <span class="pg-rank__no" :class="{ 'pg-rank__no--top': index < 3 }">{{ index + 1 }}</span>
      <span class="pg-rank__name" :title="item.name">{{ item.name }}</span>
      <span class="pg-rank__bar"><i :style="{ width: `${item.percent}%` }" /></span>
      <span class="pg-rank__value">{{ item.shown }}<em v-if="unit">{{ unit }}</em></span>
    </div>
    <div v-if="!list.length" class="pg-empty">{{ empty }}</div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { sdk } from '../sdk.js';

const props = defineProps({
  // [{ name, value }]，不用先排好
  items: { type: Array, default: () => [] },
  unit: { type: String, default: '' },
  limit: { type: Number, default: 10 },
  empty: { type: String, default: '没有数据' },
});

const list = computed(() => {
  const rows = (Array.isArray(props.items) ? props.items : [])
    .map((r) => ({ name: sdk.text(r && r.name), value: sdk.number(r && r.value) }))
    .sort((a, b) => b.value - a.value)
    .slice(0, Math.max(1, props.limit));
  const max = rows.reduce((m, r) => Math.max(m, r.value), 0);
  return rows.map((r) => ({
    ...r,
    shown: r.value.toLocaleString('zh-CN', { maximumFractionDigits: 2 }),
    percent: max > 0 ? Math.max(2, Math.round((r.value / max) * 100)) : 0,
  }));
});
</script>
