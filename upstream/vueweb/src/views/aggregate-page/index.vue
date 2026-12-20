<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AggregatePageDisplay from './runtime/shared/aggregate-page-display.vue';

/**
 * 聚合页模块壳（对齐 form-print/index.vue）。
 * 预览/展示内容统一复用 runtime/shared/aggregate-page-display.vue。
 */
defineOptions({ name: 'AggregatePage' });

const route = useRoute();

function readQueryNumber(key: string): number {
  const raw = route.query[key];
  const text = Array.isArray(raw) ? raw[0] : raw;
  const n = Number(text);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 0;
}

function readQueryString(key: string): string {
  const raw = route.query[key];
  const text = Array.isArray(raw) ? raw[0] : raw;
  return typeof text === 'string' ? text : '';
}

const systemAppId = computed(() => readQueryNumber('systemAppId'));
const columnId = computed(() => readQueryNumber('columnId'));
const nodeName = computed(() => readQueryString('nodeName'));
</script>

<template>
  <AggregatePageDisplay :system-app-id="systemAppId" :column-id="columnId" :node-name="nodeName" />
</template>
