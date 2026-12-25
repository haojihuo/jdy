<script setup lang="ts">
/** 每一小条前面的小标签：这一条在哪个网站做（来回切网站时不迷路） */
defineOptions({ name: 'BindAt' });

defineProps<{ site: 'us' | 'developer' | 'mp' }>();

const NAMES = { us: '津点云', developer: '微信开发者平台', mp: '微信公众平台' };
</script>

<template>
  <span class="wxb-at" :class="`is-${site}`">{{ NAMES[site] }}</span>
</template>
