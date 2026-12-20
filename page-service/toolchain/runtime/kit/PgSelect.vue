<template>
  <label class="pg-field">
    <span v-if="label" class="pg-field__label">{{ label }}</span>
    <select class="pg-input pg-select" :value="modelValue" :style="width ? { width: `${parseInt(width, 10)}px` } : null" @change="emit('update:modelValue', $event.target.value)">
      <option v-if="clearable" value="">{{ placeholder || '全部' }}</option>
      <option v-for="o in list" :key="o.value" :value="o.value">{{ o.label }}</option>
    </select>
  </label>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  modelValue: { type: String, default: '' },
  // ['一般', '重大'] 或 [{ label, value }]
  options: { type: Array, default: () => [] },
  label: { type: String, default: '' },
  placeholder: { type: String, default: '' },
  // 第一项放一个「全部」（值是空字符串）
  clearable: { type: Boolean, default: true },
  width: { type: [Number, String], default: 0 },
});
const emit = defineEmits(['update:modelValue']);

const list = computed(() =>
  (Array.isArray(props.options) ? props.options : []).map((o) =>
    o && typeof o === 'object' ? { label: String(o.label ?? o.value ?? ''), value: String(o.value ?? o.label ?? '') } : { label: String(o), value: String(o) },
  ),
);
</script>
