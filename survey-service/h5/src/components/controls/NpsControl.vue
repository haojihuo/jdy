<script setup lang="ts">
import type { Question } from '../../types';

/** NPS 0-10：两行 11 格，贬损 / 中立 / 推荐三色 */
const props = defineProps<{ q: Question; modelValue: number | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: number | undefined): void }>();

function cls(n: number) {
  return n <= 6 ? 'is-detractor' : n <= 8 ? 'is-passive' : 'is-promoter';
}
function pick(n: number) {
  emit('update:modelValue', props.modelValue === n ? undefined : n);
}
</script>

<template>
  <div class="nps">
    <div class="nps__grid">
      <button v-for="n in 11" :key="n" type="button" class="nps__cell" :class="[cls(n - 1), { 'is-on': modelValue === n - 1 }]" @click="pick(n - 1)">
        {{ n - 1 }}
      </button>
    </div>
    <div class="nps__labels">
      <span>{{ q.props?.lowLabel || '不可能推荐' }}</span>
      <span>{{ q.props?.highLabel || '非常愿意推荐' }}</span>
    </div>
  </div>
</template>

<style scoped>
.nps__grid {
  display: grid;
  grid-template-columns: repeat(6, 1fr);
  gap: 8px;
}
.nps__cell {
  min-height: 46px;
  border: 1.5px solid var(--line);
  border-radius: 10px;
  background: var(--card);
  font-size: 16px;
  font-weight: 600;
  color: var(--text-2);
  transition: all 0.12s;
}
.nps__cell:active {
  transform: scale(0.95);
}
.nps__cell.is-on.is-detractor {
  background: #ef4444;
  border-color: #ef4444;
  color: #fff;
}
.nps__cell.is-on.is-passive {
  background: #f59e0b;
  border-color: #f59e0b;
  color: #fff;
}
.nps__cell.is-on.is-promoter {
  background: #16a34a;
  border-color: #16a34a;
  color: #fff;
}
.nps__labels {
  display: flex;
  justify-content: space-between;
  margin-top: 8px;
  font-size: 12.5px;
  color: var(--text-3);
}
</style>
