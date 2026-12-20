<template>
  <label class="pg-field">
    <span v-if="label" class="pg-field__label">{{ label }}</span>
    <input
      class="pg-input"
      type="text"
      :value="modelValue"
      :placeholder="placeholder"
      :maxlength="100"
      :style="width ? { width: `${parseInt(width, 10)}px` } : null"
      @input="emit('update:modelValue', $event.target.value)"
      @keydown.enter="emit('enter', $event.target.value)"
    />
  </label>
</template>

<script setup>
defineProps({
  modelValue: { type: String, default: '' },
  label: { type: String, default: '' },
  placeholder: { type: String, default: '' },
  width: { type: [Number, String], default: 0 },
});
const emit = defineEmits(['update:modelValue', 'enter']);
</script>
