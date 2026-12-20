<template>
  <span class="pg-tag" :class="`pg-tag--${toneName}`"><slot /></span>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  // default / primary / success / warning / danger
  tone: { type: String, default: 'default' },
});
const toneName = computed(() => (['default', 'primary', 'success', 'warning', 'danger'].includes(props.tone) ? props.tone : 'default'));
</script>
