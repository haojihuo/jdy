<script setup lang="ts">
import { computed, ref } from 'vue';
import type { Question } from '../../types';

/** 评分：星 / 心 / 数字块，支持滑动选择 */
const props = defineProps<{ q: Question; modelValue: number | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: number | undefined): void }>();

const max = computed(() => Math.max(2, Math.min(10, Number(props.q.props?.max) || 5)));
const icon = computed<'star' | 'heart' | 'number'>(() => props.q.props?.icon ?? 'star');
const hover = ref(0);
const shown = computed(() => hover.value || props.modelValue || 0);

const TEXTS: Record<number, string[]> = {
  5: ['很差', '较差', '一般', '满意', '非常满意'],
  7: ['极差', '很差', '较差', '一般', '较好', '很好', '极好'],
  10: [],
};
const text = computed(() => {
  if (!shown.value) return props.q.props?.lowLabel || props.q.props?.highLabel ? '' : '点击打分';
  const list = TEXTS[max.value];
  if (list?.length) return list[shown.value - 1] ?? '';
  return `${shown.value} 分`;
});

function pick(n: number) {
  emit('update:modelValue', props.modelValue === n ? undefined : n);
}

/* 触屏滑动打分 */
const el = ref<HTMLElement | null>(null);
function onTouchMove(e: TouchEvent) {
  if (!el.value) return;
  const rect = el.value.getBoundingClientRect();
  const x = e.touches[0].clientX - rect.left;
  const n = Math.min(max.value, Math.max(1, Math.ceil((x / rect.width) * max.value)));
  hover.value = n;
}
function onTouchEnd() {
  if (hover.value) emit('update:modelValue', hover.value);
  hover.value = 0;
}
</script>

<template>
  <div class="rating">
    <div class="rating__labels" v-if="q.props?.lowLabel || q.props?.highLabel">
      <span>{{ q.props.lowLabel }}</span>
      <span>{{ q.props.highLabel }}</span>
    </div>
    <div
      ref="el"
      class="rating__row"
      :class="`rating__row--${icon}`"
      @touchmove.passive="onTouchMove"
      @touchend="onTouchEnd"
    >
      <button
        v-for="n in max"
        :key="n"
        type="button"
        class="rating__item"
        :class="{ 'is-on': n <= shown, 'is-exact': n === shown }"
        @click="pick(n)"
      >
        <svg v-if="icon === 'star'" viewBox="0 0 24 24" width="34" height="34">
          <path d="M12 2.5l2.9 6.1 6.7.8-4.9 4.6 1.3 6.6L12 17.3 6 20.6l1.3-6.6L2.4 9.4l6.7-.8z" :fill="n <= shown ? 'currentColor' : 'none'" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
        </svg>
        <svg v-else-if="icon === 'heart'" viewBox="0 0 24 24" width="32" height="32">
          <path d="M12 21s-7.5-4.6-9.5-9.2C1.2 8.4 3.3 4.5 7 4.5c2 0 3.5 1.1 5 3 1.5-1.9 3-3 5-3 3.7 0 5.8 3.9 4.5 7.3C19.5 16.4 12 21 12 21z" :fill="n <= shown ? 'currentColor' : 'none'" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
        </svg>
        <span v-else class="rating__num">{{ n }}</span>
      </button>
    </div>
    <div class="rating__text" :class="{ 'is-on': shown > 0 }">{{ text }}</div>
  </div>
</template>

<style scoped>
.rating__labels {
  display: flex;
  justify-content: space-between;
  margin-bottom: 6px;
  font-size: 12.5px;
  color: var(--text-3);
}
.rating__row {
  display: flex;
  justify-content: space-between;
  gap: 4px;
  touch-action: pan-y;
}
.rating__item {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  min-height: 48px;
  color: var(--line-2);
  transition: transform 0.12s, color 0.12s;
}
.rating__item.is-on {
  color: #f5a524;
}
.rating__row--heart .rating__item.is-on {
  color: #ef4b6c;
}
.rating__item.is-exact {
  transform: scale(1.18);
}
.rating__row--number .rating__item {
  min-height: 44px;
  border: 1.5px solid var(--line);
  border-radius: 10px;
  background: var(--card);
  color: var(--text-2);
  font-weight: 600;
}
.rating__row--number .rating__item.is-on {
  border-color: var(--c);
  background: var(--c-soft);
  color: var(--c);
}
.rating__row--number .rating__item.is-exact {
  background: var(--c);
  color: #fff;
  transform: none;
}
.rating__text {
  min-height: 20px;
  margin-top: 8px;
  text-align: center;
  font-size: 13.5px;
  color: var(--text-3);
  transition: color 0.15s;
}
.rating__text.is-on {
  color: var(--c);
  font-weight: 600;
}
</style>
