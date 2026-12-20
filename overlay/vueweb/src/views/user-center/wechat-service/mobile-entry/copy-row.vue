<script setup lang="ts">
import { copyWithTip } from '@/components/mobile-entry/h5-entry';

defineOptions({ name: 'BindCopyRow' });

defineProps<{ text: string; label?: string }>();
</script>

<template>
  <div class="wxb-copy">
    <span v-if="label" class="wxb-copy__label">{{ label }}</span>
    <code class="wxb-copy__text">{{ text }}</code>
    <ElButton type="primary" plain data-test="copy" @click="copyWithTip(text)">复制</ElButton>
  </div>
</template>
