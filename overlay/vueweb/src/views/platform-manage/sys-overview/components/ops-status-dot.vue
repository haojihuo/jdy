<script setup lang="ts">
import type { OpsStatus } from '@/service/api/ops-config';
import { STATUS_META } from './ops-config-view';

defineOptions({ name: 'OpsStatusDot' });
defineProps<{ status: OpsStatus; text?: string }>();
</script>

<template>
  <span class="inline-flex items-center gap-1">
    <span class="ops-dot" :style="{ background: STATUS_META[status]?.dot ?? '#909399' }" />
    <span>{{ text ?? STATUS_META[status]?.text ?? status }}</span>
  </span>
</template>

<style scoped>
.ops-dot {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 50%;
}
</style>
