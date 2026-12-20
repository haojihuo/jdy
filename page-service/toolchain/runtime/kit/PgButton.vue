<template>
  <button type="button" class="pg-btn" :class="[`pg-btn--${kind}`, { 'pg-btn--small': small }]" :disabled="disabled"><slot /></button>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  // default / primary / text
  type: { type: String, default: 'default' },
  small: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
});
const kind = computed(() => (['default', 'primary', 'text'].includes(props.type) ? props.type : 'default'));
</script>
