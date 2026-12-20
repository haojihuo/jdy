<template>
  <div class="pg-empty"><slot>{{ text }}</slot></div>
</template>

<script setup>
defineProps({
  text: { type: String, default: '没有数据' },
});
</script>
