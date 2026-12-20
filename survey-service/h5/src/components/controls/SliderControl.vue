<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 滑块：原生 range + 实时数值气泡 */
const props = defineProps<{ q: Question; modelValue: number | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: number | undefined): void }>();

const min = computed(() => Number(props.q.props?.min ?? 0));
const max = computed(() => Math.max(min.value + 1, Number(props.q.props?.max ?? 100)));
const step = computed(() => Number(props.q.props?.step) > 0 ? Number(props.q.props.step) : 1);
const unit = computed(() => props.q.props?.unit ?? '');
const value = computed(() => (props.modelValue === undefined ? (min.value + max.value) / 2 : props.modelValue));
const pct = computed(() => ((value.value - min.value) / (max.value - min.value)) * 100);

function onInput(e: Event) {
  emit('update:modelValue', Number((e.target as HTMLInputElement).value));
}
</script>

<template>
  <div class="slider" :class="{ 'has-val': modelValue !== undefined }">
    <div class="slider__bubble-wrap">
      <span class="slider__bubble" :style="{ left: `${pct}%` }">{{ modelValue === undefined ? '滑动选择' : `${modelValue}${unit}` }}</span>
    </div>
    <input class="slider__range" type="range" :min="min" :max="max" :step="step" :value="value" :style="{ '--p': `${pct}%` }" @input="onInput" @change="onInput" />
    <div class="slider__labels">
      <span>{{ min }}{{ unit }}</span>
      <span>{{ max }}{{ unit }}</span>
    </div>
  </div>
</template>

<style scoped>
.slider {
  padding-top: 30px;
}
.slider__bubble-wrap {
  position: relative;
  height: 0;
  margin: 0 14px;
}
.slider__bubble {
  position: absolute;
  bottom: 10px;
  padding: 3px 10px;
  border-radius: 999px;
  background: var(--line);
  color: var(--text-2);
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
  transform: translateX(-50%);
  transition: background 0.15s, color 0.15s;
}
.has-val .slider__bubble {
  background: var(--c);
  color: #fff;
}
.slider__range {
  width: 100%;
  height: 28px;
  margin: 0;
  padding: 0;
  border: none;
  background: transparent;
  appearance: none;
  box-shadow: none;
}
.slider__range::-webkit-slider-runnable-track {
  height: 8px;
  border-radius: 999px;
  background: linear-gradient(to right, var(--c) var(--p), var(--line) var(--p));
}
.slider__range::-webkit-slider-thumb {
  width: 28px;
  height: 28px;
  margin-top: -10px;
  border: 3px solid var(--c);
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 2px 8px rgb(0 0 0 / 18%);
  appearance: none;
}
.slider__range::-moz-range-track {
  height: 8px;
  border-radius: 999px;
  background: var(--line);
}
.slider__range::-moz-range-progress {
  height: 8px;
  border-radius: 999px;
  background: var(--c);
}
.slider__range::-moz-range-thumb {
  width: 24px;
  height: 24px;
  border: 3px solid var(--c);
  border-radius: 50%;
  background: #fff;
}
.slider__labels {
  display: flex;
  justify-content: space-between;
  margin-top: 2px;
  font-size: 12.5px;
  color: var(--text-3);
}
</style>
