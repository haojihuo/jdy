<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/**
 * 量表题（李克特）：一排由小到大的圆点连成刻度，两端显示文案，选中项文案显示在下方。
 * 两端文案优先用 props.lowLabel / highLabel，没有就用首尾选项。
 */
const props = defineProps<{ q: Question; modelValue: string | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const options = computed(() => props.q.options ?? []);
const selectedIndex = computed(() => options.value.findIndex((o) => o.id === props.modelValue));
const low = computed(() => props.q.props?.lowLabel || options.value[0]?.label || '');
const high = computed(() => props.q.props?.highLabel || options.value[options.value.length - 1]?.label || '');

/** 两端的点大、中间小，形成「越靠两端越强烈」的视觉 */
function size(i: number) {
  const n = options.value.length;
  if (n <= 1) return 30;
  const mid = (n - 1) / 2;
  return 22 + Math.round((Math.abs(i - mid) / mid) * 12);
}

function pick(id: string) {
  emit('update:modelValue', props.modelValue === id ? undefined : id);
}
</script>

<template>
  <div class="scale">
    <div class="scale__track">
      <div class="scale__line" />
      <div v-if="selectedIndex >= 0" class="scale__fill" :style="{ width: `${(selectedIndex / Math.max(1, options.length - 1)) * 100}%` }" />
      <button
        v-for="(o, i) in options"
        :key="o.id"
        type="button"
        class="scale__dot"
        :class="{ 'is-on': i === selectedIndex, 'is-passed': selectedIndex >= 0 && i < selectedIndex }"
        :style="{ '--s': `${size(i)}px` }"
        :aria-label="o.label"
        @click="pick(o.id)"
      >
        <span class="scale__inner" />
      </button>
    </div>
    <div class="scale__ends">
      <span>{{ low }}</span>
      <span>{{ high }}</span>
    </div>
    <div class="scale__picked" :class="{ 'is-on': selectedIndex >= 0 }">
      {{ selectedIndex >= 0 ? options[selectedIndex].label : '请点击圆点选择' }}
    </div>
  </div>
</template>

<style scoped>
.scale {
  padding: 4px 2px 0;
}
.scale__track {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 46px;
  padding: 0 4px;
}
.scale__line,
.scale__fill {
  position: absolute;
  left: 21px;
  right: 21px;
  top: 50%;
  height: 4px;
  border-radius: 999px;
  transform: translateY(-50%);
}
.scale__line {
  background: var(--line);
}
.scale__fill {
  right: auto;
  max-width: calc(100% - 42px);
  background: color-mix(in srgb, var(--c) 45%, transparent);
  transition: width 0.25s ease;
}
.scale__dot {
  position: relative;
  display: flex;
  width: 34px;
  height: 46px;
  align-items: center;
  justify-content: center;
}
.scale__inner {
  width: var(--s);
  height: var(--s);
  border: 2.5px solid var(--line-2);
  border-radius: 50%;
  background: var(--card);
  transition: all 0.18s ease;
}
.scale__dot.is-passed .scale__inner {
  border-color: color-mix(in srgb, var(--c) 55%, transparent);
}
.scale__dot.is-on .scale__inner {
  border-color: var(--c);
  background: var(--c);
  box-shadow: 0 0 0 6px var(--c-soft);
  transform: scale(1.08);
}
.scale__ends {
  display: flex;
  justify-content: space-between;
  margin-top: 4px;
  font-size: 12.5px;
  color: var(--text-3);
}
.scale__picked {
  margin-top: 10px;
  text-align: center;
  font-size: 13.5px;
  color: var(--text-3);
  transition: color 0.15s;
}
.scale__picked.is-on {
  color: var(--c);
  font-weight: 600;
  font-size: 15px;
}
</style>
